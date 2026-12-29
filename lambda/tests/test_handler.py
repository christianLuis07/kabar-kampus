"""Unit tests for lambda/handler.py using unittest + botocore Stubber.

Run from project root (with cache on drive D:):
    python -m unittest discover -s lambda/tests -v

No network calls and no AWS credentials are required because botocore Stubber
intercepts every S3 and SNS request locally.
"""

from __future__ import annotations

import contextlib
import copy
import io
import json
import os
import sys
import unittest
from pathlib import Path
from unittest import mock

import boto3
from botocore.response import StreamingBody
from botocore.stub import ANY, Stubber

LAMBDA_DIR = Path(__file__).resolve().parents[1]
EVENTS_DIR = LAMBDA_DIR / "events"
sys.path.insert(0, str(LAMBDA_DIR))

import handler  # noqa: E402

TOPIC_ARN = "arn:aws:sns:us-east-1:123456789012:kabar-kampus-alerts"
BUCKET = "kabar-kampus-media-123456789012"
VALID_KEY = "articles/2026/12/a1b2c3d4e5f60718293a4b5c6d7e8f90.jpg"
VALID_SHA256 = "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08"
JPEG_MAGIC = b"\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01"
PNG_MAGIC = b"\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR"


def load_event(filename: str) -> dict:
    return json.loads((EVENTS_DIR / filename).read_text(encoding="utf-8"))


def make_head_response(**overrides) -> dict:
    response = {
        "ContentLength": 245678,
        "ContentType": "image/jpeg",
        "ServerSideEncryption": "AES256",
        "ETag": '"d41d8cd98f00b204e9800998ecf8427e"',
        "Metadata": {
            "app": "kabar-kampus",
            "article-id": "42",
            "uploaded-by": "1",
            "width": "1600",
            "height": "900",
            "sha256": VALID_SHA256,
        },
    }
    metadata_override = overrides.pop("Metadata", None)
    response.update(overrides)
    if metadata_override is not None:
        response["Metadata"] = metadata_override
    return response


def make_streaming_body(data: bytes) -> StreamingBody:
    return StreamingBody(io.BytesIO(data), len(data))


def make_record(
    key: str,
    event_name: str = "ObjectCreated:Put",
    sequencer: str = "0067700C9A1B2C3D4E",
    version_id: str | None = None,
) -> dict:
    record = copy.deepcopy(load_event("s3-put-valid.json")["Records"][0])
    record["eventName"] = event_name
    record["s3"]["object"]["key"] = key
    record["s3"]["object"]["sequencer"] = sequencer
    if version_id is not None:
        record["s3"]["object"]["versionId"] = version_id
    else:
        record["s3"]["object"].pop("versionId", None)
    return record


class FakeContext:
    aws_request_id = "11111111-2222-3333-4444-555555555555"
    function_name = "kabar-kampus-s3-validator"


class HandlerTestBase(unittest.TestCase):
    base_env = {
        "SNS_TOPIC_ARN": TOPIC_ARN,
        "NOTIFY_ON_VALID": "true",
        "CHECK_MAGIC_BYTES": "false",
    }

    def setUp(self) -> None:
        env_patch = mock.patch.dict(os.environ, self.base_env, clear=False)
        env_patch.start()
        self.addCleanup(env_patch.stop)
        for opt in (
            "ALLOWED_PREFIX",
            "EXPECTED_APP",
            "MAX_BYTES",
            "MIN_DIMENSION",
            "MAX_DIMENSION",
            "MAX_PIXELS",
        ):
            if opt not in self.base_env:
                os.environ.pop(opt, None)

        self.s3 = boto3.client(
            "s3",
            region_name="us-east-1",
            aws_access_key_id="testing",
            aws_secret_access_key="testing",
        )
        self.sns = boto3.client(
            "sns",
            region_name="us-east-1",
            aws_access_key_id="testing",
            aws_secret_access_key="testing",
        )
        self.s3_stub = Stubber(self.s3)
        self.sns_stub = Stubber(self.sns)
        self.s3_stub.activate()
        self.sns_stub.activate()
        handler.set_clients(s3=self.s3, sns=self.sns)
        self.addCleanup(handler.set_clients, None, None)
        self.addCleanup(self.s3_stub.deactivate)
        self.addCleanup(self.sns_stub.deactivate)

    def expect_head(self, key: str = VALID_KEY, response: dict | None = None, version_id: str | None = None) -> None:
        params = {"Bucket": BUCKET, "Key": key}
        if version_id:
            params["VersionId"] = version_id
        self.s3_stub.add_response("head_object", response or make_head_response(), params)

    def expect_publish(self, subject: str, status: str) -> None:
        self.sns_stub.add_response(
            "publish",
            {"MessageId": "msg-001"},
            {
                "TopicArn": TOPIC_ARN,
                "Subject": subject,
                "Message": ANY,
                "MessageAttributes": {
                    "validation_status": {"DataType": "String", "StringValue": status},
                    "event_source": {"DataType": "String", "StringValue": "kabar-kampus-lambda"},
                },
            },
        )

    def run_handler(self, event: dict) -> tuple[dict, list[dict]]:
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            result = handler.lambda_handler(event, FakeContext())
        return result, self.parse_logs(buf.getvalue())

    def run_handler_expect_raise(self, event: dict, exc_type: type[BaseException]) -> tuple[BaseException, list[dict]]:
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            with self.assertRaises(exc_type) as ctx:
                handler.lambda_handler(event, FakeContext())
        return ctx.exception, self.parse_logs(buf.getvalue())

    @staticmethod
    def parse_logs(output: str) -> list[dict]:
        return [json.loads(line) for line in output.splitlines() if line.strip()]

    @staticmethod
    def validated_logs(logs: list[dict]) -> list[dict]:
        return [entry for entry in logs if entry.get("event") == "s3_object_validated"]

    def assert_stubs_exhausted(self) -> None:
        self.s3_stub.assert_no_pending_responses()
        self.sns_stub.assert_no_pending_responses()


class ValidObjectTests(HandlerTestBase):
    def test_valid_object_logs_and_publishes_once(self) -> None:
        self.expect_head()
        self.expect_publish("[Kabar Kampus] Unggahan Media: VALID", "valid")

        result, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        self.assertEqual(result["notified"], 1)
        self.assertEqual(len(logs), 1)
        entry = self.validated_logs(logs)[0]
        self.assertEqual(entry["event"], "s3_object_validated")
        self.assertEqual(entry["bucket"], BUCKET)
        self.assertEqual(entry["key"], VALID_KEY)
        self.assertEqual(entry["size"], 245678)
        self.assertEqual(entry["content_type"], "image/jpeg")
        self.assertEqual(entry["sse"], "AES256")
        self.assertEqual(entry["validation"]["status"], "valid")
        self.assertEqual(entry["validation"]["errors"], [])
        self.assertEqual(entry["validation"]["warnings"], [])
        self.assertEqual(entry["aws_request_id"], FakeContext.aws_request_id)
        self.assertEqual(entry["event_name"], "ObjectCreated:Put")
        self.assertEqual(entry["sequencer"], "0067700C9A1B2C3D4E")
        self.assertIsNone(entry["version_id"])
        expected_dedupe = handler.compute_dedupe_id(BUCKET, VALID_KEY, None, "0067700C9A1B2C3D4E")
        self.assertEqual(entry["dedupe_id"], expected_dedupe)
        self.assertEqual(len(entry["dedupe_id"]), 64)
        self.assertEqual(entry["metadata"]["app"], "kabar-kampus")
        self.assertEqual(entry["signature_check"], "disabled")
        self.assertNotIn("X-Amz-Signature", json.dumps(logs))

    def test_notify_on_valid_false_skips_sns_for_valid_but_publishes_invalid_and_warning(self) -> None:
        os.environ["NOTIFY_ON_VALID"] = "false"

        # Valid -> no SNS publish stub registered (calling publish would fail Stubber)
        self.expect_head()
        result_valid, logs_valid = self.run_handler(load_event("s3-put-valid.json"))
        self.assert_stubs_exhausted()
        self.assertEqual(result_valid["logged"], 1)
        self.assertEqual(result_valid["notified"], 0)
        self.assertFalse(self.validated_logs(logs_valid)[0]["notify"])

        # Invalid -> MUST still publish SNS
        self.expect_head(response=make_head_response(ContentLength=5_242_881))
        self.expect_publish("[Kabar Kampus] Unggahan Media: TIDAK VALID", "invalid")
        result_invalid, _ = self.run_handler(load_event("s3-put-valid.json"))
        self.assert_stubs_exhausted()
        self.assertEqual(result_invalid["notified"], 1)

        # Warning -> MUST still publish SNS
        head_no_sse = make_head_response()
        del head_no_sse["ServerSideEncryption"]
        self.expect_head(response=head_no_sse)
        self.expect_publish("[Kabar Kampus] Unggahan Media: PERINGATAN", "warning")
        result_warn, _ = self.run_handler(load_event("s3-put-valid.json"))
        self.assert_stubs_exhausted()
        self.assertEqual(result_warn["notified"], 1)


class WarningMetadataTests(HandlerTestBase):
    def test_missing_article_id_produces_warning_and_publishes(self) -> None:
        meta = make_head_response()["Metadata"]
        del meta["article-id"]
        self.expect_head(response=make_head_response(Metadata=meta))
        self.expect_publish("[Kabar Kampus] Unggahan Media: PERINGATAN", "warning")

        result, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        self.assertEqual(result["notified"], 1)
        validation = self.validated_logs(logs)[0]["validation"]
        self.assertEqual(validation["status"], "warning")
        self.assertEqual(validation["errors"], [])
        self.assertTrue(any("article_id_missing_or_zero" in w for w in validation["warnings"]))

    def test_zero_article_id_produces_warning(self) -> None:
        meta = make_head_response()["Metadata"]
        meta["article-id"] = "0"
        self.expect_head(response=make_head_response(Metadata=meta))
        self.expect_publish("[Kabar Kampus] Unggahan Media: PERINGATAN", "warning")

        _, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        self.assertEqual(self.validated_logs(logs)[0]["validation"]["status"], "warning")

    def test_missing_sse_produces_warning_and_publishes(self) -> None:
        head = make_head_response()
        del head["ServerSideEncryption"]
        self.expect_head(response=head)
        self.expect_publish("[Kabar Kampus] Unggahan Media: PERINGATAN", "warning")

        _, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        validation = self.validated_logs(logs)[0]["validation"]
        self.assertEqual(validation["status"], "warning")
        self.assertTrue(any("server_side_encryption_missing" in w for w in validation["warnings"]))


class InvalidMetadataTests(HandlerTestBase):
    def _run_invalid_case(self, key: str = VALID_KEY, response: dict | None = None) -> list[str]:
        event = {"Records": [make_record(key)]}
        self.expect_head(key=key, response=response)
        self.expect_publish("[Kabar Kampus] Unggahan Media: TIDAK VALID", "invalid")

        result, logs = self.run_handler(event)
        self.assert_stubs_exhausted()
        self.assertEqual(result["notified"], 1)
        validation = self.validated_logs(logs)[0]["validation"]
        self.assertEqual(validation["status"], "invalid")
        return validation["errors"]

    def test_wrong_content_type_vs_extension(self) -> None:
        errors = self._run_invalid_case(response=make_head_response(ContentType="image/png"))
        self.assertTrue(any("extension_content_type_mismatch" in e for e in errors))

    def test_size_exceeds_5_mib(self) -> None:
        errors = self._run_invalid_case(response=make_head_response(ContentLength=5_242_881))
        self.assertTrue(any("content_length_too_large" in e for e in errors))

    def test_missing_app_metadata(self) -> None:
        meta = make_head_response()["Metadata"]
        del meta["app"]
        errors = self._run_invalid_case(response=make_head_response(Metadata=meta))
        self.assertIn("app_metadata_missing", errors)

    def test_non_hex_svg_filename(self) -> None:
        key = "articles/2026/12/banner-kampus.svg"
        errors = self._run_invalid_case(key=key, response=make_head_response(ContentType="image/svg+xml"))
        self.assertTrue(any("key_pattern_invalid" in e for e in errors))
        self.assertTrue(any("content_type_not_allowed" in e for e in errors))
        self.assertTrue(any("extension_not_allowed" in e for e in errors))

    def test_pixels_over_16_million_and_dimension_bounds(self) -> None:
        meta = make_head_response()["Metadata"]
        meta.update({"width": "4000", "height": "4001"})
        errors = self._run_invalid_case(response=make_head_response(Metadata=meta))
        self.assertTrue(any("height_out_of_range" in e for e in errors))
        self.assertTrue(any("pixels_too_many" in e for e in errors))

    def test_dimension_below_minimum_50(self) -> None:
        meta = make_head_response()["Metadata"]
        meta.update({"width": "49", "height": "100"})
        errors = self._run_invalid_case(response=make_head_response(Metadata=meta))
        self.assertTrue(any("width_out_of_range" in e for e in errors))

    def test_missing_or_non_positive_uploaded_by_and_bad_sha256(self) -> None:
        meta = make_head_response()["Metadata"]
        meta.update({"uploaded-by": "0", "sha256": "ABCDEF"})
        errors = self._run_invalid_case(response=make_head_response(Metadata=meta))
        self.assertIn("uploaded_by_not_positive_integer", errors)
        self.assertIn("sha256_invalid_format", errors)


class PureValidateMetadataTests(unittest.TestCase):
    def test_validate_metadata_pure_with_custom_config(self) -> None:
        cfg = {
            "allowed_prefix": "media/",
            "expected_app": "kabar-kampus",
            "max_bytes": 5_242_880,
            "min_dimension": 50,
            "max_dimension": 4000,
            "max_pixels": 16_000_000,
        }
        key = "media/2026/12/a1b2c3d4e5f60718293a4b5c6d7e8f90.png"
        result = handler.validate_metadata(key, make_head_response(ContentType="image/png"), cfg)
        self.assertEqual(result["status"], "valid")

    def test_sns_subject_within_100_chars(self) -> None:
        for status in ("valid", "warning", "invalid"):
            subject = handler.build_sns_subject(status)
            self.assertLessEqual(len(subject), 100)


class EventDecodingAndBatchTests(HandlerTestBase):
    def test_url_encoded_key_decoded_and_version_id_forwarded(self) -> None:
        decoded_key = "articles/2026/12/foto berita kampus.jpg"
        version_id = "3HL4kqtJlcpXroDTDmJ+rmSpXd3dIbrHY"
        self.expect_head(key=decoded_key, version_id=version_id)
        self.expect_publish("[Kabar Kampus] Unggahan Media: TIDAK VALID", "invalid")

        result, logs = self.run_handler(load_event("s3-put-encoded-key.json"))

        self.assert_stubs_exhausted()
        self.assertEqual(result["notified"], 1)
        entry = self.validated_logs(logs)[0]
        self.assertEqual(entry["key"], decoded_key)
        self.assertEqual(entry["version_id"], version_id)
        self.assertEqual(entry["validation"]["status"], "invalid")
        self.assertTrue(any("key_pattern_invalid" in e for e in entry["validation"]["errors"]))

    def test_multi_records_processes_all_and_skips_delete(self) -> None:
        valid_key = "articles/2026/12/11111111111111111111111111111111.jpg"
        svg_key = "articles/2026/12/33333333333333333333333333333333.svg"

        self.expect_head(key=valid_key)
        self.expect_publish("[Kabar Kampus] Unggahan Media: VALID", "valid")
        self.expect_head(key=svg_key, response=make_head_response(ContentType="image/svg+xml"))
        self.expect_publish("[Kabar Kampus] Unggahan Media: TIDAK VALID", "invalid")

        result, logs = self.run_handler(load_event("s3-multi-records.json"))

        self.assert_stubs_exhausted()
        self.assertEqual(result["records"], 3)
        self.assertEqual(result["skipped"], 1)
        self.assertEqual(result["notified"], 2)
        self.assertEqual(len(logs), 3)
        skipped = [e for e in logs if e["event"] == "s3_record_skipped"]
        self.assertEqual(len(skipped), 1)
        self.assertEqual(skipped[0]["event_name"], "ObjectRemoved:Delete")

    def test_non_aws_s3_source_is_skipped(self) -> None:
        rec = make_record(VALID_KEY)
        rec["eventSource"] = "aws:sqs"
        result, logs = self.run_handler({"Records": [rec]})

        self.assert_stubs_exhausted()
        self.assertEqual(result["skipped"], 1)
        self.assertEqual(logs[0]["event"], "s3_record_skipped")


class FailureAndRetryTests(HandlerTestBase):
    def test_missing_object_404_logged_without_raise_or_sns(self) -> None:
        self.s3_stub.add_client_error(
            "head_object",
            service_error_code="404",
            http_status_code=404,
            expected_params={"Bucket": BUCKET, "Key": VALID_KEY},
        )

        result, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        self.assertEqual(result["missing"], 1)
        self.assertEqual(result["notified"], 0)
        self.assertEqual(len(logs), 1)
        self.assertEqual(logs[0]["event"], "s3_object_missing")
        self.assertEqual(logs[0]["key"], VALID_KEY)

    def test_transient_sns_failure_still_processes_remaining_records_then_raises_runtime_error(self) -> None:
        key2 = "articles/2026/12/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg"
        event = {"Records": [make_record(VALID_KEY, sequencer="01"), make_record(key2, sequencer="02")]}

        self.expect_head(key=VALID_KEY)
        self.sns_stub.add_client_error("publish", service_error_code="InternalError", http_status_code=500)
        self.expect_head(key=key2)
        self.expect_publish("[Kabar Kampus] Unggahan Media: VALID", "valid")

        exc, logs = self.run_handler_expect_raise(event, RuntimeError)

        self.assert_stubs_exhausted()
        self.assertIn("record[0]", str(exc))
        failed = [e for e in logs if e["event"] == "s3_object_processing_failed"]
        self.assertEqual(len(failed), 1)
        self.assertTrue(failed[0]["retryable"])
        self.assertEqual(len(self.validated_logs(logs)), 2)

    def test_transient_s3_slowdown_processes_remaining_record_then_raises_runtime_error(self) -> None:
        key2 = "articles/2026/12/cccccccccccccccccccccccccccccccc.jpg"
        event = {"Records": [make_record(VALID_KEY, sequencer="01"), make_record(key2, sequencer="02")]}

        self.s3_stub.add_client_error("head_object", service_error_code="SlowDown", http_status_code=503)
        self.expect_head(key=key2)
        self.expect_publish("[Kabar Kampus] Unggahan Media: VALID", "valid")

        exc, _ = self.run_handler_expect_raise(event, RuntimeError)

        self.assert_stubs_exhausted()
        self.assertIn("record[0]", str(exc))

    def test_missing_sns_topic_arn_raises_value_error_immediately(self) -> None:
        os.environ.pop("SNS_TOPIC_ARN", None)
        exc, _ = self.run_handler_expect_raise(load_event("s3-put-valid.json"), ValueError)
        self.assertIn("SNS_TOPIC_ARN", str(exc))
        self.assert_stubs_exhausted()


class MagicBytesOptionalCheckTests(HandlerTestBase):
    base_env = {
        "SNS_TOPIC_ARN": TOPIC_ARN,
        "NOTIFY_ON_VALID": "true",
        "CHECK_MAGIC_BYTES": "true",
    }

    def expect_range_get(self, data: bytes, key: str = VALID_KEY) -> None:
        self.s3_stub.add_response(
            "get_object",
            {"Body": make_streaming_body(data), "ContentLength": len(data)},
            {"Bucket": BUCKET, "Key": key, "Range": "bytes=0-15"},
        )

    def test_magic_bytes_match_is_valid(self) -> None:
        self.expect_head()
        self.expect_range_get(JPEG_MAGIC)
        self.expect_publish("[Kabar Kampus] Unggahan Media: VALID", "valid")

        _, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        entry = self.validated_logs(logs)[0]
        self.assertEqual(entry["signature_check"], "match")
        self.assertEqual(entry["validation"]["status"], "valid")

    def test_magic_bytes_mismatch_flagged_invalid(self) -> None:
        self.expect_head()
        self.expect_range_get(PNG_MAGIC)
        self.expect_publish("[Kabar Kampus] Unggahan Media: TIDAK VALID", "invalid")

        _, logs = self.run_handler(load_event("s3-put-valid.json"))

        self.assert_stubs_exhausted()
        entry = self.validated_logs(logs)[0]
        self.assertEqual(entry["signature_check"], "mismatch")
        self.assertEqual(entry["validation"]["status"], "invalid")
        self.assertTrue(any("signature_mismatch" in e for e in entry["validation"]["errors"]))


if __name__ == "__main__":
    unittest.main()
