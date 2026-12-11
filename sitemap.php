<?php
declare(strict_types=1);

header('Content-Type: application/xml; charset=UTF-8');
$urls = [
    'https://nabeman.ir',
    'https://nabeman.ir/about.html',
    'https://nabeman.ir/introduction.html',
    'https://nabeman.ir/visitor-questions.html',
];

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $url) {
    echo "  <url><loc>" . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
}
echo '</urlset>';
