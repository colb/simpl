<?php
/**
 * simpl blog CMS — Sitemap XML
 *
 * Articles, tags, catégories — tout ce que Google doit indexer.
 */
require_once __DIR__ . '/db.php';
DB::init();

$db = DB::get();
$baseUrl = site_url();

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>';
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url>
        <loc><?= escape($baseUrl) ?>/</loc>
        <changefreq>daily</changefreq>
        <priority>1.0</priority>
    </url>
    <?php
    $articles = $db->query("SELECT slug, updated_at FROM articles WHERE status='published' ORDER BY updated_at DESC")->fetchAll();
    foreach ($articles as $a):
    ?>
    <url>
        <loc><?= escape($baseUrl) ?>/article/<?= escape($a['slug']) ?></loc>
        <lastmod><?= date('Y-m-d', strtotime($a['updated_at'])) ?></lastmod>
        <changefreq>weekly</changefreq>
        <priority>0.8</priority>
    </url>
    <?php endforeach; ?>

    <?php
    $cats = $db->query("SELECT slug FROM categories")->fetchAll();
    foreach ($cats as $c):
    ?>
    <url>
        <loc><?= escape($baseUrl) ?>/category/<?= escape($c['slug']) ?></loc>
        <changefreq>weekly</changefreq>
        <priority>0.6</priority>
    </url>
    <?php endforeach; ?>

    <?php
    $tags = $db->query("SELECT slug FROM tags")->fetchAll();
    foreach ($tags as $t):
    ?>
    <url>
        <loc><?= escape($baseUrl) ?>/tag/<?= escape($t['slug']) ?></loc>
        <changefreq>weekly</changefreq>
        <priority>0.5</priority>
    </url>
    <?php endforeach; ?>
</urlset>
