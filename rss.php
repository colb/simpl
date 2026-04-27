<?php
/**
 * simpl blog CMS — Flux RSS
 *
 * Supporte ?category=slug pour un flux par catégorie.
 * Pour les trois personnes qui utilisent encore un lecteur RSS.
 */
require_once __DIR__ . '/db.php';
DB::init();

$db = DB::get();
$baseUrl = site_url();

// Filtre optionnel par catégorie
$categorySlug = trim($_GET['category'] ?? '');
$category = null;
if ($categorySlug) {
    $stmt = $db->prepare("SELECT * FROM categories WHERE slug = :slug");
    $stmt->execute([':slug' => $categorySlug]);
    $category = $stmt->fetch();
    if (!$category) {
        http_response_code(404);
        exit;
    }
}

if ($category) {
    $stmt = $db->prepare("
        SELECT * FROM articles
        WHERE status='published' AND category_id = :cid
        ORDER BY COALESCE(published_at, created_at) DESC LIMIT 20
    ");
    $stmt->execute([':cid' => $category['id']]);
    $articles = $stmt->fetchAll();
} else {
    $articles = $db->query("
        SELECT * FROM articles WHERE status='published'
        ORDER BY COALESCE(published_at, created_at) DESC LIMIT 20
    ")->fetchAll();
}

$feedTitle = $category ? site_name() . ' — ' . $category['name'] : site_name();
$feedDesc  = $category ? ($category['description'] ?: site_desc()) : site_desc();
$feedUrl   = $category
    ? $baseUrl . '/rss.php?category=' . urlencode($category['slug'])
    : $baseUrl . '/rss.php';

header('Content-Type: application/rss+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>';
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
<channel>
    <title><?= escape($feedTitle) ?></title>
    <description><?= escape($feedDesc) ?></description>
    <link><?= escape($baseUrl) ?></link>
    <atom:link href="<?= escape($feedUrl) ?>" rel="self" type="application/rss+xml"/>
    <language>fr-FR</language>
    <lastBuildDate><?= date('r') ?></lastBuildDate>
    <?php foreach ($articles as $a): ?>
    <item>
        <title><?= escape($a['title']) ?></title>
        <link><?= escape($baseUrl) ?>/article/<?= escape($a['slug']) ?></link>
        <guid isPermaLink="true"><?= escape($baseUrl) ?>/article/<?= escape($a['slug']) ?></guid>
        <description><![CDATA[<?= str_replace(']]>', ']]]]><![CDATA[>', $a['excerpt'] ?: excerpt_from_html($a['content'], 300)) ?>]]></description>
        <pubDate><?= date('r', strtotime(article_date($a))) ?></pubDate>
    </item>
    <?php endforeach; ?>
</channel>
</rss>
