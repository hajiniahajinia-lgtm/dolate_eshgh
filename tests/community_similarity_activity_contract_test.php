<?php
declare(strict_types=1);

$create_page = file_get_contents(__DIR__ . '/../create_community_page.php');
$stats_page = file_get_contents(__DIR__ . '/../community_stats.php');
if (!is_string($create_page) || !is_string($stats_page)) {
    fwrite(STDERR, "FAIL: unable to read community feature sources\n");
    exit(1);
}

$checks = [
    'similarity suggestions are attached to the actual standalone community creation page' =>
        strpos($create_page, 'id="similarCommunitySuggestions"') !== false &&
        strpos($create_page, 'action="create_community.php"') !== false,
    'suggestions use both the proposed community name and approach' =>
        strpos($create_page, "getElementById('community_name')") !== false &&
        strpos($create_page, "getElementById('community_approach')") !== false,
    'community names and approaches are safely JSON encoded for JavaScript' =>
        strpos($create_page, 'JSON_HEX_TAG') !== false &&
        strpos($create_page, 'JSON_HEX_AMP') !== false,
    'similarity ranking is advisory and limited to five results' =>
        strpos($create_page, 'slice(0,5)') !== false &&
        strpos($create_page, 'جامعه مستقل نمی‌شوند') !== false,
    'member totals are scoped to the requested community' =>
        strpos($stats_page, 'FROM community_members WHERE community_id=?') !== false,
    'activity date columns are selected from a strict table allowlist' =>
        strpos($stats_page, "['topics', 'ideas', 'community_topic_discussions']") !== false &&
        strpos($stats_page, 'community_stats_time_column') !== false,
    'recent topic and idea counts use the seven-day window and community scope' =>
        substr_count($stats_page, 'INTERVAL 7 DAY') >= 2 &&
        strpos($stats_page, 'FROM topics WHERE community_id=?') !== false &&
        strpos($stats_page, 'WHERE t.community_id=?') !== false,
    'discussion activity is counted only when its table exists' =>
        strpos($stats_page, "table_name='community_topic_discussions'") !== false &&
        strpos($stats_page, 'FROM community_topic_discussions d') !== false,
    'the report displays member count and all recent activity categories' =>
        strpos($stats_page, 'تعداد اعضای جامعه') !== false &&
        strpos($stats_page, 'موضوع‌های تازه') !== false &&
        strpos($stats_page, 'ایده‌های تازه') !== false &&
        strpos($stats_page, 'گفت‌وگوهای تازه') !== false,
    'the combined recent activity total is displayed' =>
        strpos($stats_page, '$recent_activity_total') !== false,
];

$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? "PASS: " : "FAIL: ") . $label . PHP_EOL;
    if (!$passed) $failed++;
}
if ($failed > 0) exit(1);
echo "PASS: community similarity and activity contract (" . count($checks) . " checks)\n";
