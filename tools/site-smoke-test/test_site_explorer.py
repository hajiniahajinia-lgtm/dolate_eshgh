import unittest

from site_explorer import PageParser, SAFE_PATHS, explore, safe_target


class ExplorerSafetyTests(unittest.TestCase):
    base = "https://test.example/app/"

    def test_only_allowlisted_same_origin_https_pages_are_followed(self):
        self.assertEqual(
            safe_target(self.base, self.base + "profile.php", "stats.php"),
            "stats.php",
        )
        self.assertIsNone(
            safe_target(self.base, self.base, "https://attacker.example/stats.php")
        )
        self.assertIsNone(
            safe_target(self.base, self.base, "http://test.example/app/stats.php")
        )
        self.assertIsNone(
            safe_target(self.base, self.base, "https://test.example:8443/app/stats.php")
        )
        self.assertIsNone(
            safe_target(self.base, self.base, "https://test.example/elsewhere/stats.php")
        )

    def test_community_stats_requires_one_numeric_id(self):
        self.assertEqual(
            safe_target(
                self.base,
                self.base + "profile.php",
                "community_stats.php?community_id=12",
            ),
            "community_stats.php?community_id=12",
        )
        for query in (
            "community_stats.php",
            "community_stats.php?community_id=0",
            "community_stats.php?community_id=12&other=1",
            "community_stats.php?community_id=12&community_id=13",
            "community_stats.php?community_id",
            "community_stats.php?community_id=abc",
        ):
            with self.subTest(query=query):
                self.assertIsNone(safe_target(self.base, self.base, query))

    def test_parser_keeps_field_names_but_not_values(self):
        parser = PageParser()
        parser.feed(
            '<title>Test</title><form method="post">'
            '<input type="hidden" name="csrf_token" value="SECRET">'
            '<input name="username" value="private">'
            '</form>'
        )
        self.assertEqual(parser.title_parts, ["Test"])
        self.assertEqual(parser.forms[0]["fields"], ["csrf_token", "username"])
        self.assertNotIn("SECRET", str(parser.forms))
        self.assertNotIn("private", str(parser.forms))

    def test_explorer_uses_get_only_and_excludes_side_effect_pages(self):
        class FakeClient:
            def __init__(self):
                self.paths = []

            def request(self, path):
                self.paths.append(path)
                return (
                    '<title>Profile</title><a href="stats.php">Stats</a>'
                    '<a href="community.php?id=1">Community</a>',
                    "https://test.example/app/" + path,
                    200,
                )

        client = FakeClient()
        result = explore(client, self.base, ["profile.php"])
        self.assertEqual(client.paths, ["profile.php", "stats.php"])
        self.assertEqual(result["mode"], "read_only_get")
        self.assertEqual(result["pages_checked"], 2)
        self.assertEqual(set(SAFE_PATHS), {"profile.php", "stats.php", "community_stats.php"})

    def test_invalid_start_path_is_rejected(self):
        with self.assertRaises(ValueError):
            explore(object(), self.base, ["community.php?id=1"])


if __name__ == "__main__":
    unittest.main()
