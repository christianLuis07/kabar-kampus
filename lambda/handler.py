"""Kabar Kampus - S3 ObjectCreated metadata validator (AWS Lambda, Python 3.12 / 3.13).

Flow:
    S3 ObjectCreated (prefix ``articles/``) -> this Lambda (outside VPC) ->
    one structured JSON log line per processed record (CloudWatch Logs) ->
    SNS notification (email subscription to admin).

IMPORTANT - SCOPE OF VALIDATION (METADATA ONLY, NOT A SECURITY SCAN)
    This function performs METADATA validation via ``s3.head_object`` (and, only
    when ``CHECK_MAGIC_BYTES=true``, reads the first 16 bytes via HTTP Range GET
    to verify JPEG/PNG magic bytes against ``ContentType``).

    NEITHER metadata validation NOR the optional 16-byte magic-byte check is a
    full content-security or malware scan. Full image validation (file signature,
    full decode, dimension/pixel enforcement, re-encoding via GD/Imagick to strip
    embedded payloads/EXIF, random hex naming, and SHA-256 hashing) is performed
    on the App Server BEFORE uploading to S3.

DELIVERY SEMANTICS & DUPLICATES (NO EXACTLY-ONCE GUARANTEE)
    * Amazon S3 event notifications are delivered at least once.
    * S3 invokes Lambda asynchronously. If this function raises ``RuntimeError``
      on a transient failure, Lambda retries the ENTIRE event batch (recommended:
      configure ``MaximumRetryAttempts=1`` and ``MaximumEventAgeInSeconds=3600``).
    * Because this architecture intentionally avoids external state stores such
      as DynamoDB, this function does NOT claim exactly-once delivery. Duplicate
      log entries and duplicate SNS emails can occur.
    * Each processed record includes ``dedupe_id`` =
      ``sha256(f"{bucket}|{key}|{version_id or ''}|{sequencer or ''}")``
      so operators can spot duplicate events/notifications easily.

LOOP PREVENTION
    This function is strictly read-only on S3 (``HeadObject`` and optional
    16-byte ``GetObject`` Range read). It never calls ``PutObject`` or
    ``CopyObject``. If future extensions write derived artifacts (e.g.
    thumbnails), they MUST write to a separate bucket or to a prefix excluded
    from the ``articles/`` S3 trigger filter to prevent recursive invocation
    loops.

SECURITY / SECRETS HYGIENE
    Never log AWS credentials, session tokens, request headers, or presigned URLs.

Environment variables:
    SNS_TOPIC_ARN      (required) Target SNS topic ARN.
    NOTIFY_ON_VALID    "true" (default) | "false". Warning/invalid always publish.
    CHECK_MAGIC_BYTES  "false" (default) | "true". Optional 16-byte header check.
    ALLOWED_PREFIX     default "articles/".
    EXPECTED_APP       default "kabar-kampus".
    MAX_BYTES          default 5242880 (5 MiB).
    MIN_DIMENSION      default 50 (px, per side).
    MAX_DIMENSION      default 4000 (px, per side).
    MAX_PIXELS         default 16000000.
"""

from __future__ import annotations

import hashlib
import json
import os
import re
import urllib.parse
from datetime import datetime, timezone
from typing import Any

import boto3
from botocore.config import Config
from botocore.exceptions import (
    BotoCoreError,
    ClientError,
    ConnectionClosedError,
    ConnectTimeoutError,
    EndpointConnectionError,
    ParamValidationError,
    ReadTimeoutError,
)

# ---------------------------------------------------------------------------
# Constants
# ---------------------------------------------------------------------------

DEFAULT_ALLOWED_PREFIX = "articles/"
DEFAULT_EXPECTED_APP = "kabar-kampus"
DEFAULT_MAX_BYTES = 5_242_880
DEFAULT_MIN_DIMENSION = 50
DEFAULT_MAX_DIMENSION = 4000
DEFAULT_MAX_PIXELS = 16_000_000

ALLOWED_CONTENT_TYPES = frozenset({"image/jpeg", "image/png"})
EXTENSION_TO_CONTENT_TYPE = {
    "jpg": "image/jpeg",
    "png": "image/png",
}

# Lightweight header check only (NOT a security/malware scan).
MAGIC_SIGNATURES = {
    "image/jpeg": b"\xff\xd8\xff",
    "image/png": b"\x89PNG\r\n\x1a\n",
}
MAGIC_READ_BYTES = 16

SHA256_RE = re.compile(r"^[a-f0-9]{64}$")
UINT_RE = re.compile(r"^[0-9]{1,12}$")

SAFE_METADATA_KEYS = ("app", "article-id", "uploaded-by", "width", "height", "sha256")
MAX_LOGGED_VALUE_LEN = 128

STATUS_LABELS = {
    "valid": "VALID",
    "warning": "PERINGATAN",
    "invalid": "TIDAK VALID",
}

TRANSIENT_ERROR_CODES = frozenset({
    "Throttling",
    "ThrottlingException",
    "ThrottledException",
    "RequestThrottled",
    "RequestThrottledException",
    "TooManyRequestsException",
    "SlowDown",
    "RequestTimeout",
    "RequestTimeoutException",
    "InternalError",
    "InternalErrorException",
    "InternalFailure",
    "ServiceUnavailable",
    "KMSThrottlingException",
})
NOT_FOUND_CODES = frozenset({"404", "NoSuchKey", "NotFound"})

_CLIENT_CONFIG = Config(
    retries={"mode": "standard", "max_attempts": 3},
    connect_timeout=5,
    read_timeout=10,
)


class ConfigurationError(ValueError):
    """Raised when required Lambda configuration is missing or invalid."""


class RetryableProcessingError(RuntimeError):
    """Raised after processing a batch when one or more records hit transient errors."""


# ---------------------------------------------------------------------------
# Lazy / injectable AWS clients
# ---------------------------------------------------------------------------

_s3_client: Any = None
_sns_client: Any = None


def get_s3_client() -> Any:
    global _s3_client
    if _s3_client is None:
        _s3_client = boto3.client("s3", config=_CLIENT_CONFIG)
    return _s3_client


def get_sns_client() -> Any:
    global _sns_client
    if _sns_client is None:
        _sns_client = boto3.client("sns", config=_CLIENT_CONFIG)
    return _sns_client


def set_clients(s3: Any = None, sns: Any = None) -> None:
    """Inject stubbed AWS clients in tests, or pass None to reset."""
    global _s3_client, _sns_client
    _s3_client = s3
    _sns_client = sns


# ---------------------------------------------------------------------------
# Configuration helpers
# ---------------------------------------------------------------------------


def _env_bool(name: str, default: bool) -> bool:
    raw = os.environ.get(name)
    if raw is None or raw.strip() == "":
        return default
    normalized = raw.strip().lower()
    if normalized in ("1", "true", "yes", "on"):
        return True
    if normalized in ("0", "false", "no", "off"):
        return False
    raise ConfigurationError(f"Environment variable {name} must be true/false, got {raw!r}")


def _env_int(name: str, default: int) -> int:
    raw = os.environ.get(name)
    if raw is None or raw.strip() == "":
        return default
    try:
        value = int(raw.strip())
    except ValueError as exc:
        raise ConfigurationError(f"Environment variable {name} must be an integer, got {raw!r}") from exc
    if value <= 0:
        raise ConfigurationError(f"Environment variable {name} must be > 0, got {value}")
    return value


def load_limits() -> dict[str, Any]:
    allowed_prefix = os.environ.get("ALLOWED_PREFIX", "").strip() or DEFAULT_ALLOWED_PREFIX
    expected_app = os.environ.get("EXPECTED_APP", "").strip() or DEFAULT_EXPECTED_APP
    min_dimension = _env_int("MIN_DIMENSION", DEFAULT_MIN_DIMENSION)
    max_dimension = _env_int("MAX_DIMENSION", DEFAULT_MAX_DIMENSION)
    if min_dimension > max_dimension:
        raise ConfigurationError(
            f"MIN_DIMENSION ({min_dimension}) must be <= MAX_DIMENSION ({max_dimension})"
        )
    return {
        "allowed_prefix": allowed_prefix,
        "expected_app": expected_app,
        "max_bytes": _env_int("MAX_BYTES", DEFAULT_MAX_BYTES),
        "min_dimension": min_dimension,
        "max_dimension": max_dimension,
        "max_pixels": _env_int("MAX_PIXELS", DEFAULT_MAX_PIXELS),
    }


def load_config() -> dict[str, Any]:
    topic_arn = os.environ.get("SNS_TOPIC_ARN", "").strip()
    if not topic_arn:
        raise ConfigurationError(
            "SNS_TOPIC_ARN environment variable is required "
            "(contoh: arn:aws:sns:us-east-1:<ACCOUNT_ID>:kabar-kampus-alerts)"
        )
    if not topic_arn.startswith("arn:aws:sns:"):
        raise ConfigurationError(f"SNS_TOPIC_ARN is not a valid SNS topic ARN: {topic_arn!r}")
    return {
        "sns_topic_arn": topic_arn,
        "notify_on_valid": _env_bool("NOTIFY_ON_VALID", True),
        "check_magic_bytes": _env_bool("CHECK_MAGIC_BYTES", False),
        "limits": load_limits(),
    }


def _resolve_limits(config: dict[str, Any] | None) -> dict[str, Any]:
    if config is None:
        return load_limits()
    source = config.get("limits", config) if isinstance(config, dict) else {}
    return {
        "allowed_prefix": source.get("allowed_prefix", DEFAULT_ALLOWED_PREFIX),
        "expected_app": source.get("expected_app", DEFAULT_EXPECTED_APP),
        "max_bytes": int(source.get("max_bytes", DEFAULT_MAX_BYTES)),
        "min_dimension": int(source.get("min_dimension", DEFAULT_MIN_DIMENSION)),
        "max_dimension": int(source.get("max_dimension", DEFAULT_MAX_DIMENSION)),
        "max_pixels": int(source.get("max_pixels", DEFAULT_MAX_PIXELS)),
    }


# ---------------------------------------------------------------------------
# Pure metadata validation
# ---------------------------------------------------------------------------


def _parse_uint(value: Any) -> int | None:
    if value is None or isinstance(value, bool):
        return None
    text = str(value).strip()
    if not UINT_RE.match(text):
        return None
    return int(text)


def _key_pattern(prefix: str) -> re.Pattern[str]:
    return re.compile(rf"^{re.escape(prefix)}\d{{4}}/\d{{2}}/[a-f0-9]{{32}}\.(jpg|png)$")


def validate_metadata(key: str, head: dict[str, Any], config: dict[str, Any] | None = None) -> dict[str, Any]:
    """Validate S3 object key and ``head_object`` metadata (pure function).

    Returns ``{"status": "valid"|"warning"|"invalid", "errors": [...], "warnings": [...]}``.
    This performs metadata validation only, NOT a content-security or malware scan.
    """
    limits = _resolve_limits(config)
    errors: list[str] = []
    warnings: list[str] = []

    prefix = limits["allowed_prefix"]
    metadata = {str(k).lower(): v for k, v in (head.get("Metadata") or {}).items()}
    content_type = (head.get("ContentType") or "").split(";")[0].strip().lower()

    # --- Prefix and canonical key/filename pattern --------------------------
    if not key.startswith(prefix):
        errors.append(f"key_prefix_not_allowed: key harus diawali '{prefix}'")

    pattern_match = _key_pattern(prefix).match(key)
    extension: str | None = None
    if pattern_match:
        extension = pattern_match.group(1)
    else:
        errors.append(
            f"key_pattern_invalid: key harus mengikuti pola '{prefix}YYYY/MM/<32-hex-kecil>.(jpg|png)'"
        )
        filename = key.rsplit("/", 1)[-1]
        if "." in filename:
            extension = filename.rsplit(".", 1)[-1].lower()

    # --- ContentType and extension match ------------------------------------
    if content_type not in ALLOWED_CONTENT_TYPES:
        errors.append(f"content_type_not_allowed: '{content_type or '-'}'")

    if extension is not None:
        expected_ct = EXTENSION_TO_CONTENT_TYPE.get(extension)
        if expected_ct is None:
            errors.append(f"extension_not_allowed: '.{extension}'")
        elif content_type in ALLOWED_CONTENT_TYPES and expected_ct != content_type:
            errors.append(f"extension_content_type_mismatch: '.{extension}' vs '{content_type}'")

    # --- Object size --------------------------------------------------------
    size = head.get("ContentLength")
    if not isinstance(size, int) or isinstance(size, bool):
        errors.append("content_length_missing")
    elif size <= 0:
        errors.append(f"content_length_invalid: {size}")
    elif size > limits["max_bytes"]:
        errors.append(f"content_length_too_large: {size} > {limits['max_bytes']}")

    # --- Image dimensions and pixel count -----------------------------------
    min_dim = limits["min_dimension"]
    max_dim = limits["max_dimension"]
    width = _parse_uint(metadata.get("width"))
    height = _parse_uint(metadata.get("height"))
    for field_name, raw_val, parsed_val in (
        ("width", metadata.get("width"), width),
        ("height", metadata.get("height"), height),
    ):
        if raw_val is None or str(raw_val).strip() == "":
            errors.append(f"{field_name}_missing")
        elif parsed_val is None:
            errors.append(f"{field_name}_not_integer")
        elif parsed_val < min_dim or parsed_val > max_dim:
            errors.append(f"{field_name}_out_of_range: {parsed_val} (batas {min_dim}..{max_dim})")

    if width is not None and height is not None and width > 0 and height > 0:
        pixels = width * height
        if pixels > limits["max_pixels"]:
            errors.append(f"pixels_too_many: {pixels} > {limits['max_pixels']}")

    # --- Application identity -----------------------------------------------
    app_value = metadata.get("app")
    if app_value is None or str(app_value).strip() == "":
        errors.append("app_metadata_missing")
    elif str(app_value).strip() != limits["expected_app"]:
        errors.append(f"app_metadata_mismatch: '{str(app_value)[:64]}'")

    # --- SHA-256 hash -------------------------------------------------------
    sha_value = metadata.get("sha256")
    if sha_value is None or str(sha_value).strip() == "":
        errors.append("sha256_missing")
    elif not SHA256_RE.match(str(sha_value).strip()):
        errors.append("sha256_invalid_format")

    # --- Uploader ID (required positive integer) ----------------------------
    uploaded_by_raw = metadata.get("uploaded-by")
    if uploaded_by_raw is None or str(uploaded_by_raw).strip() == "":
        errors.append("uploaded_by_missing")
    else:
        uploaded_by = _parse_uint(uploaded_by_raw)
        if uploaded_by is None or uploaded_by <= 0:
            errors.append("uploaded_by_not_positive_integer")

    # --- Article ID (optional/0 on new article creation -> warning) ---------
    article_id_raw = metadata.get("article-id")
    if article_id_raw is None or str(article_id_raw).strip() in ("", "0"):
        warnings.append("article_id_missing_or_zero: objek diunggah sebelum artikel tersimpan")
    else:
        article_id = _parse_uint(article_id_raw)
        if article_id is None or article_id <= 0:
            errors.append("article_id_not_positive_integer")

    # --- Server-Side Encryption (absent -> warning) -------------------------
    if not head.get("ServerSideEncryption"):
        warnings.append("server_side_encryption_missing: ServerSideEncryption tidak ditemukan")

    status = "invalid" if errors else ("warning" if warnings else "valid")
    return {"status": status, "errors": errors, "warnings": warnings}


def check_magic_bytes(content_type: str, first_bytes: bytes) -> bool | None:
    """Compare leading bytes against known JPEG/PNG signatures.

    Returns True/False, or None if ``content_type`` is unsupported.
    Lightweight consistency check ONLY, not a security/malware scan.
    """
    signature = MAGIC_SIGNATURES.get(content_type)
    if signature is None:
        return None
    return first_bytes.startswith(signature)


# ---------------------------------------------------------------------------
# Logging, error classification, and SNS formatting helpers
# ---------------------------------------------------------------------------


def compute_dedupe_id(bucket: str, key: str, version_id: str | None, sequencer: str | None) -> str:
    raw = f"{bucket}|{key}|{version_id or ''}|{sequencer or ''}"
    return hashlib.sha256(raw.encode("utf-8")).hexdigest()


def emit_log(entry: dict[str, Any]) -> None:
    """Emit a single structured JSON log line to stdout (CloudWatch Logs)."""
    payload = dict(entry)
    payload.setdefault("logged_at", datetime.now(timezone.utc).isoformat(timespec="milliseconds"))
    print(json.dumps(payload, ensure_ascii=False, sort_keys=True, default=str))


def _error_code(exc: ClientError) -> str:
    return str(exc.response.get("Error", {}).get("Code", ""))


def _http_status(exc: ClientError) -> int:
    return int(exc.response.get("ResponseMetadata", {}).get("HTTPStatusCode", 0) or 0)


def is_not_found(exc: BaseException) -> bool:
    return isinstance(exc, ClientError) and (
        _error_code(exc) in NOT_FOUND_CODES or _http_status(exc) == 404
    )


def is_transient(exc: BaseException) -> bool:
    if isinstance(exc, (EndpointConnectionError, ConnectTimeoutError, ReadTimeoutError, ConnectionClosedError)):
        return True
    if isinstance(exc, ClientError):
        return _error_code(exc) in TRANSIENT_ERROR_CODES or _http_status(exc) >= 500
    return False


def _is_retryable_sns_error(exc: BaseException) -> bool:
    if isinstance(exc, ClientError):
        return exc.operation_name == "Publish"
    return isinstance(exc, BotoCoreError) and not isinstance(exc, ParamValidationError)


def _short(value: Any) -> Any:
    if value is None:
        return None
    text = str(value)
    return text if len(text) <= MAX_LOGGED_VALUE_LEN else text[:MAX_LOGGED_VALUE_LEN] + "..."


def _safe_metadata_subset(head: dict[str, Any]) -> dict[str, Any]:
    raw = {str(k).lower(): v for k, v in (head.get("Metadata") or {}).items()}
    return {k: _short(raw.get(k)) for k in SAFE_METADATA_KEYS if k in raw}


def build_sns_subject(status: str) -> str:
    label = STATUS_LABELS.get(status, status.upper())
    return f"[Kabar Kampus] Unggahan Media: {label}"[:100]


def build_sns_message(entry: dict[str, Any]) -> str:
    meta = entry.get("metadata") or {}
    validation = entry.get("validation") or {}
    status_label = STATUS_LABELS.get(validation.get("status", ""), str(validation.get("status", "-")))

    lines = [
        "Ringkasan Validasi Metadata Media S3 - Kabar Kampus",
        "",
        f"Status validasi : {status_label}",
        f"Bucket          : {entry.get('bucket')}",
        f"Key             : {entry.get('key')}",
        f"Ukuran (byte)   : {entry.get('size')}",
        f"Content-Type    : {entry.get('content_type') or '-'}",
        f"Enkripsi (SSE)  : {entry.get('sse') or '-'}",
        f"Dimensi         : {meta.get('width', '-')} x {meta.get('height', '-')}",
        f"ID Artikel      : {meta.get('article-id', '-')}",
        f"Diunggah oleh   : {meta.get('uploaded-by', '-')}",
        f"Waktu event     : {entry.get('event_time') or '-'}",
        f"Nama event      : {entry.get('event_name') or '-'}",
        f"dedupe_id       : {entry.get('dedupe_id')}",
    ]

    errors = validation.get("errors") or []
    warnings = validation.get("warnings") or []
    if errors:
        lines.append("")
        lines.append("Daftar kesalahan:")
        lines.extend(f"- {err}" for err in errors)
    if warnings:
        lines.append("")
        lines.append("Daftar peringatan:")
        lines.extend(f"- {warn}" for warn in warnings)

    lines.extend([
        "",
        "Catatan:",
        "- Pemeriksaan Lambda ini adalah validasi metadata objek S3, bukan pemindaian keamanan isi berkas/malware.",
        "- Validasi isi gambar penuh (dekode dan re-encode) dilakukan di App Server sebelum unggah ke S3.",
        "- Notifikasi S3 bersifat at-least-once; pesan dengan dedupe_id sama menandakan event duplikat.",
    ])
    return "\n".join(lines)


# ---------------------------------------------------------------------------
# Record processing
# ---------------------------------------------------------------------------


def _read_first_bytes(bucket: str, key: str, version_id: str | None) -> bytes:
    params: dict[str, Any] = {
        "Bucket": bucket,
        "Key": key,
        "Range": f"bytes=0-{MAGIC_READ_BYTES - 1}",
    }
    if version_id:
        params["VersionId"] = version_id
    response = get_s3_client().get_object(**params)
    body = response["Body"]
    try:
        return body.read(MAGIC_READ_BYTES)
    finally:
        close = getattr(body, "close", None)
        if callable(close):
            close()


def process_record(record: dict[str, Any], config: dict[str, Any], request_id: str | None) -> str:
    """Process one S3 event record. Returns: skipped | missing | logged | notified."""
    event_source = record.get("eventSource")
    event_name = record.get("eventName", "")
    if event_source != "aws:s3" or not str(event_name).startswith("ObjectCreated:"):
        emit_log({
            "event": "s3_record_skipped",
            "reason": "unsupported_event_source_or_name",
            "event_source": event_source,
            "event_name": event_name,
            "aws_request_id": request_id,
        })
        return "skipped"

    s3_info = record.get("s3") or {}
    bucket = (s3_info.get("bucket") or {}).get("name", "")
    obj = s3_info.get("object") or {}
    key = urllib.parse.unquote_plus(obj.get("key", ""))
    version_id = obj.get("versionId") or None
    sequencer = obj.get("sequencer") or None
    event_time = record.get("eventTime")
    dedupe_id = compute_dedupe_id(bucket, key, version_id, sequencer)

    base_fields = {
        "bucket": bucket,
        "key": key,
        "event_name": event_name,
        "event_time": event_time,
        "sequencer": sequencer,
        "version_id": version_id,
        "aws_request_id": request_id,
        "dedupe_id": dedupe_id,
    }

    head_params: dict[str, Any] = {"Bucket": bucket, "Key": key}
    if version_id:
        head_params["VersionId"] = version_id

    try:
        head = get_s3_client().head_object(**head_params)
    except ClientError as exc:
        if is_not_found(exc):
            emit_log({
                "event": "s3_object_missing",
                **base_fields,
                "detail": "HeadObject mengembalikan 404/NoSuchKey; objek sudah dihapus atau belum tersedia.",
            })
            return "missing"
        raise

    validation = validate_metadata(key, head, config)
    content_type = (head.get("ContentType") or "").split(";")[0].strip().lower()

    signature_check = "disabled"
    if config["check_magic_bytes"]:
        size = head.get("ContentLength")
        if content_type in MAGIC_SIGNATURES and isinstance(size, int) and not isinstance(size, bool) and size > 0:
            try:
                first_bytes = _read_first_bytes(bucket, key, version_id)
                matched = check_magic_bytes(content_type, first_bytes)
                signature_check = "match" if matched else "mismatch"
                if matched is False:
                    validation["errors"].append(
                        f"signature_mismatch: 16 byte pertama tidak sesuai dengan '{content_type}'"
                    )
            except ClientError as exc:
                if is_not_found(exc):
                    emit_log({
                        "event": "s3_object_missing",
                        **base_fields,
                        "detail": "GetObject range mengembalikan 404/NoSuchKey.",
                    })
                    return "missing"
                if is_transient(exc):
                    raise
                signature_check = "unavailable"
                validation["warnings"].append(f"signature_check_unavailable: {_error_code(exc)}")
            except BotoCoreError as exc:
                if is_transient(exc):
                    raise
                signature_check = "unavailable"
                validation["warnings"].append(f"signature_check_unavailable: {type(exc).__name__}")
        else:
            signature_check = "skipped"

        validation["status"] = (
            "invalid"
            if validation["errors"]
            else ("warning" if validation["warnings"] else "valid")
        )

    should_notify = validation["status"] != "valid" or config["notify_on_valid"]
    log_entry = {
        "event": "s3_object_validated",
        **base_fields,
        "size": head.get("ContentLength"),
        "content_type": content_type or None,
        "sse": head.get("ServerSideEncryption"),
        "metadata": _safe_metadata_subset(head),
        "validation": validation,
        "signature_check": signature_check,
        "notify": should_notify,
        "check_scope": "metadata_only_not_content_security_scan",
    }
    emit_log(log_entry)

    if not should_notify:
        return "logged"

    get_sns_client().publish(
        TopicArn=config["sns_topic_arn"],
        Subject=build_sns_subject(validation["status"]),
        Message=build_sns_message(log_entry),
        MessageAttributes={
            "validation_status": {
                "DataType": "String",
                "StringValue": validation["status"],
            },
            "event_source": {
                "DataType": "String",
                "StringValue": "kabar-kampus-lambda",
            },
        },
    )
    return "notified"


# ---------------------------------------------------------------------------
# AWS Lambda entrypoint
# ---------------------------------------------------------------------------


def lambda_handler(event: dict[str, Any], context: Any) -> dict[str, int]:
    """AWS Lambda entry point for S3 ObjectCreated notifications."""
    config = load_config()  # Raises ConfigurationError (ValueError) if SNS_TOPIC_ARN missing.
    request_id = getattr(context, "aws_request_id", None)

    records = (event or {}).get("Records") or []
    summary = {
        "records": len(records),
        "skipped": 0,
        "missing": 0,
        "logged": 0,
        "notified": 0,
        "failed_transient": 0,
        "failed_permanent": 0,
    }

    if not records:
        emit_log({
            "event": "s3_event_without_records",
            "s3_event": (event or {}).get("Event"),
            "aws_request_id": request_id,
        })
        return summary

    transient_failures: list[str] = []
    for index, record in enumerate(records):
        try:
            outcome = process_record(record, config, request_id)
            summary[outcome] += 1
        except Exception as exc:  # noqa: BLE001 - classify every record failure individually
            retryable = is_transient(exc) or _is_retryable_sns_error(exc)
            obj = (record.get("s3") or {}).get("object") or {}
            emit_log({
                "event": "s3_object_processing_failed",
                "record_index": index,
                "key": urllib.parse.unquote_plus(obj.get("key", "")),
                "error_type": type(exc).__name__,
                "error_code": _error_code(exc) if isinstance(exc, ClientError) else None,
                "error": _short(str(exc)),
                "retryable": retryable,
                "aws_request_id": request_id,
            })
            if retryable:
                summary["failed_transient"] += 1
                transient_failures.append(f"record[{index}]: {type(exc).__name__}")
            else:
                summary["failed_permanent"] += 1

    if transient_failures:
        # Raise RuntimeError so Lambda async retry re-invokes the event.
        # Note: records that already succeeded will be processed again (at-least-once).
        raise RetryableProcessingError(
            f"{len(transient_failures)} record gagal transien: {', '.join(transient_failures)}"
        )

    return summary
