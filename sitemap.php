<?php
declare(strict_types=1);

header('Content-Type: application/xml; charset=UTF-8');
$urls = [
    'https://dolateeshgh.kesug.com',
    'https://dolateeshgh.kesug.com/about.html',
    'https://dolateeshgh.kesug.com/introduction.html',
    'https://dolateeshgh.kesug.com/visitor-questions.html',
];

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $url) {
    echo "  <url><loc>" . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
}
echo '</urlset>';
