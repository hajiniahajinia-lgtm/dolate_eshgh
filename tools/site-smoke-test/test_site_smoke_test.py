import unittest

from site_smoke_test import (
    HiddenInputParser,
    SameOriginRedirectHandler,
    national_id,
    origin,
    parse_hidden,
    validate_target,
)


class SmokeTestHelpers(unittest.TestCase):
    def test_hidden_csrf_input_is_parsed(self):
        html = '<form><input type="hidden" name="csrf_token" value="abc123"></form>'
        self.assertEqual(parse_hidden(html)["csrf_token"], "abc123")

    def test_generated_national_id_has_valid_checksum(self):
        code = national_id()
        self.assertEqual(len(code), 10)
        digits = [int(ch) for ch in code]
        self.assertNotEqual(len(set(digits[:9])), 1)
        total = sum(digits[i] * (10 - i) for i in range(9))
        remainder = total % 11
        expected = remainder if remainder < 2 else 11 - remainder
        self.assertEqual(digits[9], expected)

    def test_remote_host_requires_exact_confirmation(self):
        with self.assertRaises(ValueError):
            validate_target("https://example.test/", None)
        with self.assertRaises(ValueError):
            validate_target("https://example.test/", "other.test")
        self.assertEqual(
            validate_target("https://example.test/", "EXAMPLE.TEST"),
            "https://example.test/",
        )

    def test_non_https_is_rejected(self):
        with self.assertRaises(ValueError):
            validate_target("http://example.test/", "example.test")

    def test_embedded_credentials_are_rejected(self):
        with self.assertRaises(ValueError):
            validate_target("https://user:pass@example.test/", "example.test")

    def test_origin_includes_port(self):
        self.assertNotEqual(origin("https://example.test/"), origin("https://example.test:8443/"))


if __name__ == "__main__":
    unittest.main()
