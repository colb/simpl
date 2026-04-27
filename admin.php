<?php
/**
 * simpl blog CMS — Panneau d'administration
 *
 * Tout l'admin est dans ce fichier. Oui, UN SEUL fichier.
 * Parce que si t'as besoin de 47 fichiers pour un blog,
 * t'as raté ta vie de développeur.
 */
require_once __DIR__ . '/db.php';
secure_session_start();
DB::init();

$db = DB::get();
$action = $_GET['action'] ?? 'dashboard';

// ── Auth — la porte d'entrée de ton empire ──
if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Anti brute-force : délai progressif basé sur les échecs
        $attempts = $_SESSION['login_attempts'] ?? 0;
        $lastAttempt = $_SESSION['login_last_attempt'] ?? 0;
        $lockDelay = min($attempts * 2, 30); // 0s, 2s, 4s, 6s... max 30s
        $locked = ($attempts > 2 && (time() - $lastAttempt) < $lockDelay);

        if ($locked) {
            $loginError = 'Trop de tentatives. Reessayez dans ' . $lockDelay . ' secondes.';
        } elseif (!verify_csrf()) {
            $loginError = true;
        } elseif (
            str_starts_with(ADMIN_PASSWORD, '$2y$')
                ? password_verify($_POST['password'], ADMIN_PASSWORD)
                : hash_equals(ADMIN_PASSWORD, $_POST['password'])
        ) {
            // Régénérer l'ID de session — anti fixation de session, le minimum syndical
            session_regenerate_id(true);
            $_SESSION['admin_logged_in'] = true;
            unset($_SESSION['login_attempts'], $_SESSION['login_last_attempt']);
            header('Location: admin.php');
            exit;
        } else {
            $_SESSION['login_attempts'] = $attempts + 1;
            $_SESSION['login_last_attempt'] = time();
            $loginError = true;
        }
    }
    admin_login($loginError ?? false);
    exit;
}

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: index.php');
    exit;
}

// Pas admin ? Casse-toi.
require_admin();

// ── Stats pour la sidebar — le badge rouge qui te nargue ──
$pendingComments = $db->query("SELECT COUNT(*) FROM comments WHERE status='pending'")->fetchColumn();

// ── Dispatch — le routeur le plus basique du monde, et ça suffit ──
switch ($action) {
    case 'dashboard': admin_dashboard(); break;
    case 'purge-cache':
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) page_cache_clear();
        header('Location: admin.php');
        exit;
    case 'articles': admin_articles(); break;
    case 'edit': admin_edit(); break;
    case 'delete-article': admin_delete_article(); break;
    case 'comments': admin_comments(); break;
    case 'approve-comment': admin_approve_comment(); break;
    case 'delete-comment': admin_delete_comment(); break;
    case 'tags': admin_tags(); break;
    case 'delete-tag': admin_delete_tag(); break;
    case 'categories': admin_categories(); break;
    case 'delete-category': admin_delete_category(); break;
    case 'medias': admin_medias(); break;
    case 'delete-media': admin_delete_media(); break;
    case 'bulk-delete-media': admin_bulk_delete_media(); break;
    case 'optimize-medias': admin_optimize_medias(); break;
    case 'settings': admin_settings(); break;
    default: header('Location: admin.php'); break;
}

// ══════════════════════════════════════
// LOGIN — le videur du club
// ══════════════════════════════════════
/** @param string|bool $error */
function admin_login($error = false) {
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <base href="<?= escape(site_url()) ?>/">
    <title>Connexion — <?= escape(site_name()) ?></title>
    <link rel="stylesheet" href="<?= css_url() ?>">
</head>
<body>
<div class="login-page">
    <div class="login-box">
        <h1><?= escape(site_name()) ?></h1>
        <p>Espace administration</p>
        <?php if ($error): ?>
            <div class="alert alert-error"><?= is_string($error) ? escape($error) : 'Mot de passe incorrect. Essaie encore.' ?></div>
        <?php endif; ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="password" name="password" placeholder="Mot de passe" autofocus>
            <button type="submit" class="btn btn-primary">Se connecter</button>
        </form>
    </div>
</div>
</body>
</html>
    <?php
}

// ══════════════════════════════════════
// DASHBOARD — les chiffres qui flattent ton ego
// ══════════════════════════════════════
function admin_dashboard() {
    global $db, $pendingComments;

    $totalArticles = $db->query("SELECT COUNT(*) FROM articles WHERE status='published'")->fetchColumn();
    $totalDrafts = $db->query("SELECT COUNT(*) FROM articles WHERE status='draft'")->fetchColumn();
    $monthViews = $db->query("SELECT COALESCE(SUM(count),0) FROM page_views WHERE viewed_at >= date('now','localtime','-30 days')")->fetchColumn();
    $topArticle = $db->query("SELECT title, views FROM articles WHERE status='published' ORDER BY views DESC LIMIT 1")->fetch();

    // Données pour le graphique — 30 jours de stats que personne consulte
    $chartData = $db->query("
        SELECT viewed_at, SUM(count) as total
        FROM page_views
        WHERE viewed_at >= date('now','localtime','-30 days')
        GROUP BY viewed_at ORDER BY viewed_at ASC
    ")->fetchAll();

    $lastArticles = $db->query("SELECT * FROM articles ORDER BY created_at DESC LIMIT 8")->fetchAll();

    admin_layout_start('Dashboard', 'dashboard');
    ?>
    <div class="admin-topbar">
        <h1>Dashboard</h1>
        <div style="display:flex; gap:10px;">
            <form method="post" action="admin.php?action=purge-cache" style="display:inline;" onsubmit="return confirm('Vider le cache ?')"><?= csrf_field() ?><button type="submit" class="btn btn-outline btn-sm">Purger le cache</button></form>
            <a href="admin.php?action=edit" class="btn btn-danger">+ Nouvel article</a>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-label">Articles publies</div>
            <div class="stat-value"><?= $totalArticles ?></div>
            <div class="stat-change"><?= $totalDrafts ?> brouillon<?= $totalDrafts > 1 ? 's' : '' ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Vues (30 jours)</div>
            <div class="stat-value"><?= number_format($monthViews) ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Commentaires en attente</div>
            <div class="stat-value"><?= $pendingComments ?></div>
            <?php if ($pendingComments > 0): ?>
            <div class="stat-change" style="color:#e67e22;"><a href="admin.php?action=comments">A moderer</a></div>
            <?php endif; ?>
        </div>
        <div class="stat-card">
            <div class="stat-label">Article le + lu</div>
            <div class="stat-value" style="font-size:16px; line-height:1.4;"><?= $topArticle ? escape($topArticle['title']) : '—' ?></div>
            <?php if ($topArticle): ?>
            <div class="stat-change"><?= $topArticle['views'] ?> vues</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h3>Vues — 30 derniers jours</h3>
        <canvas id="viewsChart" height="80"></canvas>
    </div>

    <div class="card">
        <h3>Derniers articles</h3>
        <table class="data-table">
            <thead><tr><th>Titre</th><th>Statut</th><th>Date</th><th>Vues</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($lastArticles as $a): ?>
                <tr>
                    <td><strong><?= escape($a['title']) ?></strong></td>
                    <td><span class="status-badge status-<?= $a['status'] ?>"><?= $a['status'] === 'published' ? 'Publie' : 'Brouillon' ?></span></td>
                    <td><?= format_date(article_date($a)) ?></td>
                    <td><?= $a['status'] === 'published' ? $a['views'] : '—' ?></td>
                    <td>
                        <div class="table-actions">
                            <a href="admin.php?action=edit&id=<?= $a['id'] ?>">Editer</a>
                            <?php if ($a['status'] === 'published'): ?>
                            <a href="article/<?= escape($a['slug']) ?>" target="_blank">Voir</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
    <script>
    const ctx = document.getElementById('viewsChart').getContext('2d');
    const chartData = <?= json_encode($chartData) ?>;
    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: chartData.map(d => d.viewed_at.substring(5)),
            datasets: [{ data: chartData.map(d => d.total), backgroundColor: 'rgba(231,76,60,.6)', borderRadius: 4 }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, grid: { color: '#f0f0f0' } }, x: { grid: { display: false } } }
        }
    });
    </script>
    <?php
    admin_layout_end();
}

// ══════════════════════════════════════
// LISTE DES ARTICLES — ton oeuvre au complet
// ══════════════════════════════════════
function admin_articles() {
    global $db;

    $articles = $db->query("
        SELECT a.*, GROUP_CONCAT(t.name, ', ') as tag_names
        FROM articles a
        LEFT JOIN article_tags at2 ON a.id = at2.article_id
        LEFT JOIN tags t ON at2.tag_id = t.id
        GROUP BY a.id ORDER BY a.created_at DESC
    ")->fetchAll();

    admin_layout_start('Articles', 'articles');
    ?>
    <div class="admin-topbar">
        <h1>Articles (<?= count($articles) ?>)</h1>
        <a href="admin.php?action=edit" class="btn btn-danger">+ Nouvel article</a>
    </div>

    <div class="card">
        <table class="data-table">
            <thead><tr><th>Titre</th><th>Tags</th><th>Statut</th><th>Date</th><th>Vues</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($articles as $a): ?>
                <tr>
                    <td><strong><?= escape($a['title'] ?: '(Sans titre)') ?></strong></td>
                    <td style="color:#999; font-size:12px;"><?= escape($a['tag_names'] ?? '') ?></td>
                    <td><span class="status-badge status-<?= $a['status'] ?>"><?= $a['status'] === 'published' ? 'Publie' : 'Brouillon' ?></span></td>
                    <td><?= format_date(article_date($a)) ?></td>
                    <td><?= $a['views'] ?></td>
                    <td>
                        <div class="table-actions">
                            <a href="admin.php?action=edit&id=<?= $a['id'] ?>">Editer</a>
                            <form method="post" action="admin.php?action=delete-article" style="display:inline;" onsubmit="return confirm('Supprimer cet article ?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $a['id'] ?>"><button type="submit" class="delete">Suppr.</button></form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    admin_layout_end();
}

// ══════════════════════════════════════
// ÉDITEUR — là où la magie opère (ou pas)
// ══════════════════════════════════════
function admin_edit() {
    global $db;

    $id = $_GET['id'] ?? null;
    $article = null;
    $articleTags = [];
    $categories = $db->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll();

    if ($id) {
        $stmt = $db->prepare("SELECT * FROM articles WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $article = $stmt->fetch();
        if (!$article) { header('Location: admin.php?action=articles'); exit; }

        $articleTags = $db->prepare("SELECT t.name FROM tags t JOIN article_tags at2 ON t.id = at2.tag_id WHERE at2.article_id = :id");
        $articleTags->execute([':id' => $id]);
        $articleTags = $articleTags->fetchAll(PDO::FETCH_COLUMN);
    }

    // ── Sauvegarde — le moment de vérité ──
    $saved = !empty($_GET['saved']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
        $title = trim($_POST['title'] ?? '');
        $content = $_POST['content'] ?? '';
        $excerpt = trim($_POST['excerpt'] ?? '') ?: excerpt_from_html($content);
        $slug = trim($_POST['slug'] ?? '') ?: slugify($title);
        // On slugifie quand même, au cas où le mec tape des espaces à la main
        $slug = slugify($slug);
        $status = in_array($_POST['status'] ?? '', ['draft', 'published']) ? $_POST['status'] : 'draft';
        $meta_description = trim($_POST['meta_description'] ?? '');
        $cover_image = trim($_POST['cover_image'] ?? '');
        $tags = array_filter(array_map('trim', explode(',', $_POST['tags'] ?? '')));
        $published_at = trim($_POST['published_at'] ?? '') ?: null;
        $category_id = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;

        // Unicité du slug — parce que deux articles avec la même URL c'est le bordel
        if ($id) {
            $check = $db->prepare("SELECT id FROM articles WHERE slug = :slug AND id != :id");
            $check->execute([':slug' => $slug, ':id' => $id]);
        } else {
            $check = $db->prepare("SELECT id FROM articles WHERE slug = :slug");
            $check->execute([':slug' => $slug]);
        }
        if ($check->fetch()) {
            $slug .= '-' . time();
        }

        // Si on publie et qu'il n'y a pas de date de publication, on la met maintenant
        if ($status === 'published' && !$published_at) {
            $published_at = date('Y-m-d H:i:s');
        }

        if ($id) {
            $stmt = $db->prepare("UPDATE articles SET title=:title, slug=:slug, content=:content, excerpt=:excerpt,
                cover_image=:cover, status=:status, meta_description=:meta, published_at=:pub_at,
                category_id=:cat_id, updated_at=datetime('now','localtime')
                WHERE id=:id");
            $stmt->execute([
                ':title' => $title, ':slug' => $slug, ':content' => $content,
                ':excerpt' => $excerpt, ':cover' => $cover_image, ':status' => $status,
                ':meta' => $meta_description, ':pub_at' => $published_at,
                ':cat_id' => $category_id, ':id' => $id,
            ]);
        } else {
            $stmt = $db->prepare("INSERT INTO articles (title, slug, content, excerpt, cover_image, status, meta_description, published_at, category_id)
                VALUES (:title, :slug, :content, :excerpt, :cover, :status, :meta, :pub_at, :cat_id)");
            $stmt->execute([
                ':title' => $title, ':slug' => $slug, ':content' => $content,
                ':excerpt' => $excerpt, ':cover' => $cover_image, ':status' => $status,
                ':meta' => $meta_description, ':pub_at' => $published_at, ':cat_id' => $category_id,
            ]);
            $id = $db->lastInsertId();
        }

        // Tags — on vire tout et on remet, c'est plus simple que de diff
        $db->prepare("DELETE FROM article_tags WHERE article_id = :id")->execute([':id' => $id]);
        foreach ($tags as $tagName) {
            $tagSlug = slugify($tagName);
            if (!$tagSlug) continue;
            $db->prepare("INSERT OR IGNORE INTO tags (name, slug) VALUES (:name, :slug)")
                ->execute([':name' => $tagName, ':slug' => $tagSlug]);
            $tagId = $db->prepare("SELECT id FROM tags WHERE slug = :slug");
            $tagId->execute([':slug' => $tagSlug]);
            $tagId = $tagId->fetchColumn();
            $db->prepare("INSERT OR IGNORE INTO article_tags (article_id, tag_id) VALUES (:aid, :tid)")
                ->execute([':aid' => $id, ':tid' => $tagId]);
        }

        page_cache_clear();
        // Redirection vers l'URL canonique avec l'id — évite les doublons sur save répété
        header('Location: admin.php?action=edit&id=' . $id . '&saved=1');
        exit;
    }

    admin_layout_start($article ? 'Editer : ' . $article['title'] : 'Nouvel article', 'articles');
    ?>
    <?php if ($saved): ?>
        <div class="alert alert-success">Article sauvegarde !</div>
    <?php endif; ?>

    <form method="post" id="article-form">
        <?= csrf_field() ?>
        <div class="admin-topbar">
            <a href="admin.php?action=articles" class="btn btn-outline" style="font-size:14px;">Articles</a>
            <div style="display:flex; gap:10px;">
                <?php if ($article): ?>
                    <?php if ($article['status'] === 'published'): ?>
                    <a href="article/<?= escape($article['slug']) ?>" target="_blank" class="btn btn-outline">Apercu</a>
                    <?php else: ?>
                    <a href="article/<?= escape($article['slug']) ?>?preview=<?= escape(preview_secret()) ?>" target="_blank" class="btn btn-outline">Apercu brouillon</a>
                    <?php endif; ?>
                <?php endif; ?>
                <button type="submit" value="draft" class="btn btn-outline">Sauver brouillon</button>
                <button type="submit" value="published" class="btn btn-success">Publier</button>
            </div>
        </div>

        <div class="editor-layout">
            <div class="editor-content">
                <input class="editor-title-input" type="text" name="title"
                       placeholder="Titre de l'article..."
                       value="<?= escape($article['title'] ?? '') ?>">

                <div class="editorjs-wrapper">
                    <div id="editorjs"></div>
                </div>
                <button type="button" class="btn btn-sm btn-outline editor-media-btn" onclick="openMediaPicker('editor')">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;margin-right:4px;"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>
                    Inserer une image depuis la bibliotheque
                </button>
                <input type="hidden" name="content" id="content-field">
            </div>

            <div class="editor-sidebar-panel">
                <div class="editor-panel">
                    <h4>Image de couverture</h4>
                    <div class="img-upload-zone" id="cover-upload-zone">
                        <?php if (!empty($article['cover_image'])): ?>
                            <img src="<?= escape($article['cover_image']) ?>" id="cover-preview">
                        <?php else: ?>
                            <span>Glissez une image ou cliquez</span>
                        <?php endif; ?>
                        <input type="file" accept="image/*" id="cover-file-input">
                    </div>
                    <button type="button" class="btn btn-sm btn-outline" style="margin-top:8px;width:100%;" onclick="openMediaPicker('cover')">Choisir depuis la bibliotheque</button>
                    <input type="hidden" name="cover_image" id="cover-image-field"
                           value="<?= escape($article['cover_image'] ?? '') ?>">
                </div>

                <div class="editor-panel">
                    <h4>Tags</h4>
                    <div class="tag-input-wrap" id="tag-input-wrap">
                        <input type="text" placeholder="Ajouter un tag..." id="tag-text-input">
                    </div>
                    <input type="hidden" name="tags" id="tags-field"
                           value="<?= escape(implode(',', $articleTags)) ?>">
                    <div class="form-hint">Appuyez sur Entree pour ajouter</div>
                </div>

                <?php if ($categories): ?>
                <div class="editor-panel">
                    <h4>Categorie</h4>
                    <div class="form-group" style="margin-bottom:0;">
                        <select name="category_id" style="font-size:13px;">
                            <option value="">— Aucune —</option>
                            <?php foreach ($categories as $cat): ?>
                            <option value="<?= $cat['id'] ?>" <?= ($article['category_id'] ?? null) == $cat['id'] ? 'selected' : '' ?>><?= escape($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <?php endif; ?>

                <div class="editor-panel">
                    <h4>URL (slug)</h4>
                    <div class="form-group">
                        <div class="form-hint" style="margin-bottom:6px;">/article/</div>
                        <input type="text" name="slug" id="slug-input" placeholder="mon-article"
                               value="<?= escape($article['slug'] ?? '') ?>"
                               style="font-family: monospace; font-size:13px;">
                    </div>
                </div>

                <div class="editor-panel">
                    <h4>Date de publication</h4>
                    <div class="form-group">
                        <input type="datetime-local" name="published_at"
                               value="<?= escape(!empty($article['published_at']) ? date('Y-m-d\TH:i', strtotime($article['published_at'])) : '') ?>"
                               style="font-size:13px;">
                        <div class="form-hint">Vide = date de publication automatique</div>
                    </div>
                </div>

                <div class="editor-panel">
                    <h4>Extrait</h4>
                    <div class="form-group">
                        <textarea name="excerpt" rows="3" placeholder="Resume de l'article (optionnel, genere automatiquement si vide)"
                                  style="font-size:13px;"><?= escape($article['excerpt'] ?? '') ?></textarea>
                    </div>
                </div>

                <div class="editor-panel">
                    <h4>SEO — Meta description</h4>
                    <div class="form-group">
                        <textarea name="meta_description" rows="3" id="meta-desc"
                                  placeholder="Description pour les moteurs de recherche (160 car. max)"
                                  style="font-size:13px;"><?= escape($article['meta_description'] ?? '') ?></textarea>
                        <div class="form-hint"><span id="meta-count">0</span> / 160 caracteres</div>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <!-- Modal Media Picker — doit être AVANT le script qui y attache des events -->
    <div id="media-picker-modal" class="mp-modal">
        <div class="mp-backdrop" onclick="closeMediaPicker()"></div>
        <div class="mp-dialog">
            <div class="mp-header">
                <h3>Bibliotheque de medias</h3>
                <div class="mp-header-actions">
                    <button type="button" id="mp-delete-btn" class="btn btn-sm btn-outline delete mp-grid-only" style="display:none;" onclick="mpBulkDelete()">
                        Supprimer (<span id="mp-delete-count">0</span>)
                    </button>
                    <input type="text" id="media-picker-search" placeholder="Filtrer..." class="mp-search mp-grid-only">
                    <button type="button" class="btn btn-sm btn-outline" onclick="closeMediaPicker()">Fermer</button>
                </div>
            </div>
            <div class="mp-body">
                <!-- Vue grille -->
                <div id="mp-grid-view">
                    <p class="mp-hint">Cliquez sur une image pour la selectionner — cochez pour supprimer</p>
                    <div id="media-picker-grid" class="mp-grid"></div>
                </div>
                <!-- Vue détail — aperçu + choix de taille -->
                <div id="mp-detail-view" style="display:none;">
                    <button type="button" class="btn btn-sm btn-outline mp-back-btn" onclick="mpBackToGrid()">&larr; Retour</button>
                    <div class="mp-detail">
                        <div class="mp-detail-preview">
                            <img id="mp-detail-img" src="" alt="">
                        </div>
                        <div class="mp-detail-info">
                            <h4 id="mp-detail-name"></h4>
                            <p id="mp-detail-dims" class="mp-detail-meta"></p>
                            <div class="mp-detail-label">Taille a inserer :</div>
                            <div id="mp-detail-sizes" class="mp-detail-sizes"></div>
                            <button type="button" class="btn btn-success mp-insert-btn" onclick="mpInsertSelected()">Inserer l'image</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Editor.js — l'éditeur bloc par bloc -->
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/editorjs@2.30.6"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/header@2.8.1"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/list@1.9.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/quote@2.7.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/code@2.9.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/delimiter@1.4.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/image@2.10.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/embed@2.7.6"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/raw@2.5.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/inline-code@1.5.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/marker@1.4.0"></script>
    <script src="https://cdn.jsdelivr.net/npm/@editorjs/underline@1.1.0"></script>
    <script>
    // ── Contenu existant — JSON Editor.js ou HTML legacy (Quill) ──
    const existingContent = <?= json_encode($article['content'] ?? '') ?>;
    let initialData = undefined;
    if (existingContent) {
        try {
            initialData = JSON.parse(existingContent);
        } catch (e) {
            // HTML legacy : on l'encapsule dans un bloc Raw pour ne rien perdre
            initialData = { blocks: [{ type: 'raw', data: { html: existingContent } }] };
        }
    }

    // ── Editor.js — init ──
    const editorConfig = {
        holder: 'editorjs',
        placeholder: 'Commencez à écrire...',
    };
    if (initialData) editorConfig.data = initialData;

    const editor = new EditorJS({
        ...editorConfig,
        tools: {
            header: {
                class: Header,
                config: { levels: [1, 2, 3, 4], defaultLevel: 2 }
            },
            list: {
                class: List,
                inlineToolbar: true,
                config: { defaultStyle: 'unordered' }
            },
            quote: {
                class: Quote,
                inlineToolbar: true,
                config: { quotePlaceholder: 'Citation...', captionPlaceholder: 'Auteur' }
            },
            code: CodeTool,
            delimiter: Delimiter,
            image: {
                class: ImageTool,
                config: {
                    uploader: {
                        uploadByFile(file) {
                            const formData = new FormData();
                            formData.append('image', file);
                            return fetch('api.php?action=upload', { method: 'POST', body: formData, headers: {'X-CSRF-TOKEN': CSRF_TOKEN} })
                                .then(r => r.json())
                                .then(data => ({
                                    success: data.url ? 1 : 0,
                                    file: { url: data.url }
                                }));
                        },
                        uploadByUrl(url) {
                            return Promise.resolve({ success: 1, file: { url } });
                        }
                    }
                }
            },
            embed: {
                class: Embed,
                config: { services: { youtube: true, vimeo: true, twitter: true, instagram: true } }
            },
            raw: RawTool,
            inlineCode: InlineCode,
            marker: Marker,
            underline: Underline,
        }
    });

    // ── Submit — async parce qu'editor.save() c'est une promesse ──
    let _submitStatus = 'draft';
    document.querySelectorAll('#article-form button[type="submit"]').forEach(btn => {
        btn.addEventListener('click', () => { _submitStatus = btn.value; });
    });

    document.getElementById('article-form').addEventListener('submit', async function(e) {
        e.preventDefault();
        try {
            const outputData = await editor.save();
            document.getElementById('content-field').value = JSON.stringify(outputData);
        } catch (err) {
            console.error('Erreur editor.save()', err);
            document.getElementById('content-field').value = '';
        }
        // Injecter le status dans un champ hidden (les boutons submit ne passent pas via .submit())
        let statusField = document.getElementById('_status_field');
        if (!statusField) {
            statusField = document.createElement('input');
            statusField.type = 'hidden';
            statusField.name = 'status';
            statusField.id = '_status_field';
            this.appendChild(statusField);
        }
        statusField.value = _submitStatus;
        this.submit();
    });

    // ── Upload image de couverture ──
    function bindCoverUpload() {
        const el = document.getElementById('cover-file-input');
        if (!el) return;
        el.addEventListener('change', async function() {
            const file = this.files[0];
            if (!file) return;
            const formData = new FormData();
            formData.append('image', file);
            try {
                const res = await fetch('api.php?action=upload', { method: 'POST', body: formData, headers: {'X-CSRF-TOKEN': CSRF_TOKEN} });
                const data = await res.json();
                if (data.url) {
                    document.getElementById('cover-image-field').value = data.url;
                    const zone = document.getElementById('cover-upload-zone');
                    const previewImg = document.createElement('img');
                    previewImg.src = data.url;
                    previewImg.id = 'cover-preview';
                    const fileInp = document.createElement('input');
                    fileInp.type = 'file';
                    fileInp.accept = 'image/*';
                    fileInp.id = 'cover-file-input';
                    zone.innerHTML = '';
                    zone.appendChild(previewImg);
                    zone.appendChild(fileInp);
                    bindCoverUpload();
                }
            } catch(e) { alert('Erreur upload'); }
        });
    }
    bindCoverUpload();

    // ── Slug auto ──
    document.getElementById('slug-input').addEventListener('input', function() {
        this.value = this.value.replace(/\s+/g, '-').toLowerCase();
    });

    // ── Tags input ──
    const tagsField = document.getElementById('tags-field');
    const tagWrap   = document.getElementById('tag-input-wrap');
    const tagInput  = document.getElementById('tag-text-input');
    let currentTags = tagsField.value ? tagsField.value.split(',').filter(t => t.trim()) : [];

    function renderTags() {
        tagWrap.querySelectorAll('.tag-item').forEach(el => el.remove());
        currentTags.forEach((tag, i) => {
            const span = document.createElement('span');
            span.className = 'tag-item';
            span.textContent = tag;
            const rm = document.createElement('span');
            rm.className = 'remove-tag';
            rm.dataset.i = i;
            rm.textContent = '×';
            span.appendChild(rm);
            tagWrap.insertBefore(span, tagInput);
        });
        tagsField.value = currentTags.join(',');
    }

    tagInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const val = this.value.trim();
            if (val && !currentTags.includes(val)) { currentTags.push(val); renderTags(); }
            this.value = '';
        }
        if (e.key === 'Backspace' && !this.value && currentTags.length) {
            currentTags.pop(); renderTags();
        }
    });

    tagWrap.addEventListener('click', function(e) {
        if (e.target.classList.contains('remove-tag')) {
            currentTags.splice(parseInt(e.target.dataset.i), 1);
            renderTags();
        }
        tagInput.focus();
    });

    renderTags();

    // ── Compteur meta description ──
    const metaDesc  = document.getElementById('meta-desc');
    const metaCount = document.getElementById('meta-count');
    function updateMetaCount() { metaCount.textContent = metaDesc.value.length; }
    metaDesc.addEventListener('input', updateMetaCount);
    updateMetaCount();

    // ══════════════════════════════════════
    // MEDIA PICKER — parcourir la bibliothèque
    // ══════════════════════════════════════
    let _mpMode = null;          // 'cover' | 'editor'
    let _mpFiles = [];           // cache des fichiers chargés
    let _mpSelected = new Set(); // URLs sélectionnées pour suppression
    let _mpCurrentFile = null;   // fichier en cours de détail

    function openMediaPicker(mode) {
        _mpMode = mode;
        _mpSelected.clear();
        _mpCurrentFile = null;
        const modal = document.getElementById('media-picker-modal');
        document.getElementById('media-picker-search').value = '';
        document.getElementById('mp-delete-btn').style.display = 'none';
        // Afficher la grille, masquer le détail
        document.getElementById('mp-grid-view').style.display = '';
        document.querySelectorAll('.mp-grid-only').forEach(el => el.classList.remove('mp-hidden'));
        document.getElementById('mp-detail-view').style.display = 'none';
        modal.classList.add('open');
        document.getElementById('media-picker-grid').innerHTML = '<p style="text-align:center;color:#999;padding:40px;">Chargement...</p>';

        fetch('api.php?action=medias')
            .then(r => r.json())
            .then(data => {
                _mpFiles = data.files || [];
                renderMediaPicker(_mpFiles);
            })
            .catch(() => {
                document.getElementById('media-picker-grid').innerHTML = '<p style="text-align:center;color:#c00;padding:40px;">Erreur de chargement</p>';
            });
    }

    function renderMediaPicker(files) {
        const grid = document.getElementById('media-picker-grid');
        if (!files.length) {
            grid.innerHTML = '<p style="text-align:center;color:#999;padding:40px;">Aucune image</p>';
            return;
        }
        grid.innerHTML = files.map(f => {
            const sel = _mpSelected.has(f.url) ? ' selected' : '';
            return '<div class="mp-item' + sel + '" data-url="' + f.url + '" title="' + f.name + '">' +
                '<div class="mp-check">' +
                    '<input type="checkbox" class="mp-cb"' + (sel ? ' checked' : '') + '>' +
                '</div>' +
                '<img src="' + f.url + '" alt="' + f.name + '" loading="lazy">' +
                '<span class="mp-name">' + f.name + '</span>' +
            '</div>';
        }).join('');
    }

    // ── Vue détail : aperçu + choix de taille ──
    function mpShowDetail(file) {
        _mpCurrentFile = file;
        document.getElementById('mp-grid-view').style.display = 'none';
        document.querySelectorAll('.mp-grid-only').forEach(el => el.classList.add('mp-hidden'));
        const detail = document.getElementById('mp-detail-view');
        detail.style.display = '';

        document.getElementById('mp-detail-img').src = file.url;
        document.getElementById('mp-detail-name').textContent = file.name;
        const dimEl = document.getElementById('mp-detail-dims');
        dimEl.textContent = file.width && file.height ? file.width + ' × ' + file.height + ' px' : '';

        // Construire les options de taille
        const sizesWrap = document.getElementById('mp-detail-sizes');
        sizesWrap.innerHTML = '';
        const sizes = file.sizes || { original: { url: file.url, label: 'Originale' } };
        const keys = ['original', 'large', 'medium', 'thumb'];
        let first = true;
        keys.forEach(key => {
            if (!sizes[key]) return;
            const label = document.createElement('label');
            label.className = 'mp-size-option';
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'mp-size';
            radio.value = sizes[key].url;
            if (first) { radio.checked = true; first = false; }
            label.appendChild(radio);
            label.appendChild(document.createTextNode(' ' + sizes[key].label));
            sizesWrap.appendChild(label);
        });
    }

    function mpBackToGrid() {
        _mpCurrentFile = null;
        document.getElementById('mp-grid-view').style.display = '';
        document.querySelectorAll('.mp-grid-only').forEach(el => el.classList.remove('mp-hidden'));
        document.getElementById('mp-detail-view').style.display = 'none';
    }

    function mpInsertSelected() {
        const radio = document.querySelector('input[name="mp-size"]:checked');
        if (!radio) return;
        const url = radio.value;

        if (_mpMode === 'cover') {
            document.getElementById('cover-image-field').value = url;
            const zone = document.getElementById('cover-upload-zone');
            let preview = document.getElementById('cover-preview');
            if (!preview) {
                preview = document.createElement('img');
                preview.id = 'cover-preview';
                zone.querySelector('span')?.remove();
                zone.insertBefore(preview, zone.querySelector('input'));
            }
            preview.src = url;
        } else if (_mpMode === 'editor') {
            // Insérer via le plugin Image d'EditorJS
            const idx = editor.blocks.getBlocksCount();
            editor.blocks.insert('image', {
                file: { url: url },
                caption: '',
                withBorder: false,
                stretched: false,
                withBackground: false,
            }, {}, idx, true);
        }
        closeMediaPicker();
    }

    function closeMediaPicker() {
        document.getElementById('media-picker-modal').classList.remove('open');
        _mpMode = null;
        _mpCurrentFile = null;
        _mpSelected.clear();
    }

    function mpUpdateDeleteBtn() {
        const btn = document.getElementById('mp-delete-btn');
        const count = _mpSelected.size;
        btn.style.display = count > 0 ? 'inline-flex' : 'none';
        document.getElementById('mp-delete-count').textContent = count;
    }

    // Clic sur la grille — détail ou toggle sélection
    document.getElementById('media-picker-grid').addEventListener('click', function(e) {
        const item = e.target.closest('.mp-item');
        if (!item) return;
        const url = item.dataset.url;
        const cb = item.querySelector('.mp-cb');

        // Clic sur la checkbox → mode suppression
        if (e.target.classList.contains('mp-cb') || e.target.closest('.mp-check')) {
            if (!e.target.classList.contains('mp-cb')) cb.checked = !cb.checked;
            if (cb.checked) {
                _mpSelected.add(url);
                item.classList.add('selected');
            } else {
                _mpSelected.delete(url);
                item.classList.remove('selected');
            }
            mpUpdateDeleteBtn();
            return;
        }

        // Clic sur l'image → ouvrir le détail avec choix de taille
        const file = _mpFiles.find(f => f.url === url);
        if (file) mpShowDetail(file);
    });

    // Suppression en masse depuis le picker
    async function mpBulkDelete() {
        const urls = Array.from(_mpSelected);
        if (!urls.length) return;
        if (!confirm('Supprimer ' + urls.length + ' image(s) et leurs variantes ?')) return;

        try {
            const form = new FormData();
            form.append('csrf', CSRF_TOKEN);
            form.append('files', JSON.stringify(urls));
            await fetch('admin.php?action=bulk-delete-media', { method: 'POST', body: form });
        } catch(e) {}

        _mpFiles = _mpFiles.filter(f => !_mpSelected.has(f.url));
        _mpSelected.clear();
        mpUpdateDeleteBtn();
        renderMediaPicker(_mpFiles);
    }

    // Recherche / filtre
    document.getElementById('media-picker-search').addEventListener('input', function() {
        const q = this.value.toLowerCase();
        const filtered = _mpFiles.filter(f => f.name.toLowerCase().includes(q));
        renderMediaPicker(filtered);
    });

    // Fermer avec Escape
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeMediaPicker();
    });
    </script>
    <?php
    admin_layout_end();
}

// ══════════════════════════════════════
// SUPPRIMER ARTICLE — irréversible, t'es prévenu
// ══════════════════════════════════════
function admin_delete_article() {
    global $db;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=articles'); exit; }
    $db->prepare("DELETE FROM articles WHERE id = :id")->execute([':id' => (int)($_POST['id'] ?? 0)]);
    page_cache_clear();
    header('Location: admin.php?action=articles');
    exit;
}

// ══════════════════════════════════════
// COMMENTAIRES — la foire aux opinions non-sollicitées
// ══════════════════════════════════════
function admin_comments() {
    global $db, $pendingComments;

    $filter = $_GET['filter'] ?? 'pending';
    $validFilters = ['pending', 'approved', 'all'];
    if (!in_array($filter, $validFilters)) $filter = 'pending';
    $where = $filter === 'all' ? '' : "WHERE c.status = " . $db->quote($filter);

    $comments = $db->query("
        SELECT c.*, a.title as article_title, a.slug as article_slug
        FROM comments c
        LEFT JOIN articles a ON c.article_id = a.id
        $where ORDER BY c.created_at DESC LIMIT 100
    ")->fetchAll();

    admin_layout_start('Commentaires', 'comments');
    ?>
    <div class="admin-topbar">
        <h1>Commentaires</h1>
        <div style="display:flex; gap:8px;">
            <a href="admin.php?action=comments&filter=pending" class="btn btn-sm <?= $filter==='pending' ? 'btn-primary' : 'btn-outline' ?>">En attente (<?= $pendingComments ?>)</a>
            <a href="admin.php?action=comments&filter=approved" class="btn btn-sm <?= $filter==='approved' ? 'btn-primary' : 'btn-outline' ?>">Approuves</a>
            <a href="admin.php?action=comments&filter=all" class="btn btn-sm <?= $filter==='all' ? 'btn-primary' : 'btn-outline' ?>">Tous</a>
        </div>
    </div>

    <?php if (empty($comments)): ?>
        <p style="color:#999; text-align:center; padding:60px;">Aucun commentaire. Le silence est d'or.</p>
    <?php endif; ?>

    <?php foreach ($comments as $c): ?>
    <div class="comment-admin-card">
        <div class="comment-admin-avatar">
            <?= strtoupper(mb_substr($c['author_name'], 0, 1)) ?>
        </div>
        <div class="comment-admin-body">
            <div class="comment-admin-header">
                <span class="name"><?= escape($c['author_name']) ?></span>
                <span class="on-article">sur &laquo; <?= escape($c['article_title'] ?? '?') ?> &raquo;</span>
                <span class="date"><?= time_ago($c['created_at']) ?></span>
            </div>
            <?php if ($c['author_email']): ?>
                <div style="font-size:12px; color:#bbb; margin-bottom:6px;"><?= escape($c['author_email']) ?></div>
            <?php endif; ?>
            <div class="comment-admin-text"><?= nl2br(escape($c['content'])) ?></div>
            <div style="display:flex; gap:8px; align-items:center;">
                <?php if ($c['status'] === 'pending'): ?>
                <form method="post" action="admin.php?action=approve-comment" style="display:inline;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><button type="submit" class="btn btn-sm btn-success">Approuver</button></form>
                <?php endif; ?>
                <form method="post" action="admin.php?action=delete-comment" style="display:inline;" onsubmit="return confirm('Supprimer ce commentaire ?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><button type="submit" class="btn btn-sm btn-outline delete">Supprimer</button></form>
                <span class="status-badge status-<?= $c['status'] ?>" style="margin-left:8px;">
                    <?= $c['status'] === 'pending' ? 'En attente' : ($c['status'] === 'approved' ? 'Approuve' : 'Rejete') ?>
                </span>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    <?php
    admin_layout_end();
}

function admin_approve_comment() {
    global $db;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=comments'); exit; }
    $db->prepare("UPDATE comments SET status='approved' WHERE id=:id")->execute([':id' => (int)($_POST['id'] ?? 0)]);
    page_cache_clear();
    header('Location: admin.php?action=comments&filter=approved');
    exit;
}

function admin_delete_comment() {
    global $db;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=comments'); exit; }
    $db->prepare("DELETE FROM comments WHERE id=:id")->execute([':id' => (int)($_POST['id'] ?? 0)]);
    page_cache_clear();
    header('Location: admin.php?action=comments');
    exit;
}

// ══════════════════════════════════════
// TAGS — les petites étiquettes qu'on colle partout
// ══════════════════════════════════════
function admin_tags() {
    global $db;

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
        $name = trim($_POST['tag_name'] ?? '');
        if ($name) {
            $slug = slugify($name);
            $db->prepare("INSERT OR IGNORE INTO tags (name, slug) VALUES (:name, :slug)")
                ->execute([':name' => $name, ':slug' => $slug]);
        }
    }

    $tags = $db->query("
        SELECT t.*, COUNT(at2.article_id) as article_count
        FROM tags t LEFT JOIN article_tags at2 ON t.id = at2.tag_id
        GROUP BY t.id ORDER BY t.name ASC
    ")->fetchAll();

    admin_layout_start('Tags', 'tags');
    ?>
    <div class="admin-topbar"><h1>Tags (<?= count($tags) ?>)</h1></div>

    <div class="card">
        <form method="post" style="display:flex; gap:12px; margin-bottom:24px;">
            <?= csrf_field() ?>
            <input type="text" name="tag_name" placeholder="Nouveau tag..." style="flex:1; padding:10px 14px; border:1.5px solid #e8e8e8; border-radius:8px; font-size:14px; font-family:inherit;">
            <button type="submit" class="btn btn-primary">Ajouter</button>
        </form>

        <table class="data-table">
            <thead><tr><th>Nom</th><th>Slug</th><th>Articles</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($tags as $t): ?>
                <tr>
                    <td><strong><?= escape($t['name']) ?></strong></td>
                    <td style="color:#999; font-family:monospace; font-size:12px;"><?= escape($t['slug']) ?></td>
                    <td><?= $t['article_count'] ?></td>
                    <td>
                        <div class="table-actions">
                            <a href="tag/<?= escape($t['slug']) ?>" target="_blank">Voir</a>
                            <form method="post" action="admin.php?action=delete-tag" style="display:inline;" onsubmit="return confirm('Supprimer ce tag ?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $t['id'] ?>"><button type="submit" class="delete">Suppr.</button></form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    admin_layout_end();
}

function admin_delete_tag() {
    global $db;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=tags'); exit; }
    $db->prepare("DELETE FROM tags WHERE id=:id")->execute([':id' => (int)($_POST['id'] ?? 0)]);
    header('Location: admin.php?action=tags');
    exit;
}

// ══════════════════════════════════════
// MEDIAS — la bibliothèque de tes images
// ══════════════════════════════════════
function admin_medias() {
    // Scanner le dossier uploads — on ne montre que les originaux
    $files = [];
    $uploadDir = UPLOAD_DIR;
    // Suffixes générés par le pipeline d'optimisation — on les exclut de l'affichage
    $variantPattern = '/_(?:thumb|medium|large)\.\w+$/';

    if (is_dir($uploadDir)) {
        $dirs = glob($uploadDir . '*', GLOB_ONLYDIR) ?: [];
        $rootFiles = glob($uploadDir . '*.{jpg,jpeg,png,gif,webp,svg}', GLOB_BRACE) ?: [];
        foreach ($rootFiles as $f) {
            if (preg_match($variantPattern, basename($f))) continue;
            $files[] = [
                'path' => $f,
                'url' => UPLOAD_URL . basename($f),
                'name' => basename($f),
                'size' => filesize($f),
                'date' => filemtime($f),
            ];
        }
        foreach ($dirs as $dir) {
            $subFiles = glob($dir . '/*.{jpg,jpeg,png,gif,webp,svg}', GLOB_BRACE) ?: [];
            $subName = basename($dir);
            foreach ($subFiles as $f) {
                if (preg_match($variantPattern, basename($f))) continue;
                $files[] = [
                    'path' => $f,
                    'url' => UPLOAD_URL . $subName . '/' . basename($f),
                    'name' => basename($f),
                    'size' => filesize($f),
                    'date' => filemtime($f),
                    'folder' => $subName,
                ];
            }
        }
    }

    // Trier par date décroissante — les plus récentes d'abord
    usort($files, fn($a, $b) => $b['date'] - $a['date']);

    // Calculer la taille totale (original + variantes) pour chaque fichier
    foreach ($files as &$f) {
        $totalSize = $f['size'];
        $base = preg_replace('/\.\w+$/', '', $f['path']);
        foreach (['_thumb.webp', '_medium.webp', '_large.webp'] as $suffix) {
            $variant = $base . $suffix;
            if (file_exists($variant)) $totalSize += filesize($variant);
        }
        $f['total_size'] = $totalSize;
    }
    unset($f);

    // Compter les images non optimisées
    $unoptimized = 0;
    foreach ($files as $f) {
        if (!img_meta_get($f['url'])) $unoptimized++;
    }

    admin_layout_start('Medias', 'medias');
    ?>
    <div class="admin-topbar">
        <h1>Medias (<?= count($files) ?>)</h1>
        <div class="admin-topbar-actions">
            <button type="button" id="bulk-delete-btn" class="btn btn-outline delete" style="display:none;" onclick="bulkDelete()">
                Supprimer la selection (<span id="bulk-count">0</span>)
            </button>
            <?php if ($unoptimized > 0): ?>
            <form method="post" action="admin.php?action=optimize-medias" style="display:inline;">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-outline" onclick="this.textContent='Optimisation en cours...';this.disabled=true;this.form.submit();">
                    Optimiser <?= $unoptimized ?> image<?= $unoptimized > 1 ? 's' : '' ?>
                </button>
            </form>
            <?php endif; ?>
            <label class="btn btn-danger" style="cursor:pointer;">
                + Uploader une image
                <input type="file" accept="image/*" id="media-upload-input" style="display:none;" multiple>
            </label>
        </div>
    </div>

    <?php if (!empty($_GET['optimized'])): ?>
        <div style="background:#d4edda;color:#155724;padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:14px;">
            <?= (int)$_GET['optimized'] ?> image(s) optimisee(s) — variantes WebP et miniatures generees.
        </div>
    <?php endif; ?>

    <?php if (empty($files)): ?>
        <p style="color:#999; text-align:center; padding:60px;">Aucun media. Le dossier uploads est aussi vide que ton inspiration.</p>
    <?php else: ?>
    <div class="media-toolbar">
        <label class="media-select-all"><input type="checkbox" id="select-all-media"> Tout selectionner</label>
    </div>
    <div class="media-grid">
        <?php foreach ($files as $i => $f): ?>
        <div class="media-card" data-url="<?= escape($f['url']) ?>">
            <div class="media-thumb">
                <input type="checkbox" class="media-checkbox" data-url="<?= escape($f['url']) ?>">
                <img src="<?= escape($f['url']) ?>" alt="<?= escape($f['name']) ?>" loading="lazy">
            </div>
            <div class="media-info">
                <div class="media-name" title="<?= escape($f['name']) ?>"><?= escape($f['name']) ?></div>
                <div class="media-meta">
                    <?= round($f['size'] / 1024) ?> Ko
                    <?php if ($f['total_size'] > $f['size']): ?>
                        <span class="media-meta-total">(total: <?= round($f['total_size'] / 1024) ?> Ko)</span>
                    <?php endif; ?>
                    <?php if (isset($f['folder'])): ?> — <?= escape($f['folder']) ?><?php endif; ?>
                </div>
                <div class="media-actions">
                    <button type="button" class="btn btn-sm btn-outline copy-url-btn" data-url="<?= escape($f['url']) ?>">Copier URL</button>
                    <form method="post" action="admin.php?action=delete-media" style="display:inline;" onsubmit="return confirm('Supprimer cette image et ses variantes ?')"><?= csrf_field() ?><input type="hidden" name="file" value="<?= escape($f['url']) ?>"><button type="submit" class="btn btn-sm btn-outline delete">Supprimer</button></form>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <form id="bulk-delete-form" method="post" action="admin.php?action=bulk-delete-media" style="display:none;">
        <?= csrf_field() ?>
        <input type="hidden" name="files" id="bulk-delete-files" value="">
    </form>

    <script>
    // ── Sélection multiple ──
    const checkboxes = document.querySelectorAll('.media-checkbox');
    const selectAllCb = document.getElementById('select-all-media');
    const bulkBtn = document.getElementById('bulk-delete-btn');
    const bulkCount = document.getElementById('bulk-count');

    function updateBulkUI() {
        const checked = document.querySelectorAll('.media-checkbox:checked');
        const count = checked.length;
        bulkBtn.style.display = count > 0 ? 'inline-flex' : 'none';
        bulkCount.textContent = count;
        // Highlight des cartes sélectionnées
        document.querySelectorAll('.media-card').forEach(card => {
            const cb = card.querySelector('.media-checkbox');
            card.classList.toggle('selected', cb && cb.checked);
        });
    }

    checkboxes.forEach(cb => cb.addEventListener('change', () => {
        updateBulkUI();
        // Mettre à jour le "tout sélectionner"
        const total = checkboxes.length;
        const checked = document.querySelectorAll('.media-checkbox:checked').length;
        selectAllCb.checked = checked === total;
        selectAllCb.indeterminate = checked > 0 && checked < total;
    }));

    if (selectAllCb) {
        selectAllCb.addEventListener('change', function() {
            checkboxes.forEach(cb => { cb.checked = this.checked; });
            updateBulkUI();
        });
    }

    function bulkDelete() {
        const checked = document.querySelectorAll('.media-checkbox:checked');
        const urls = Array.from(checked).map(cb => cb.dataset.url);
        if (!urls.length) return;
        if (!confirm('Supprimer ' + urls.length + ' image(s) et leurs variantes ?')) return;
        document.getElementById('bulk-delete-files').value = JSON.stringify(urls);
        document.getElementById('bulk-delete-form').submit();
    }

    // Upload direct depuis la page médias
    document.getElementById('media-upload-input').addEventListener('change', async function() {
        const files = this.files;
        for (let i = 0; i < files.length; i++) {
            const formData = new FormData();
            formData.append('image', files[i]);
            try {
                await fetch('api.php?action=upload', { method: 'POST', body: formData, headers: {'X-CSRF-TOKEN': CSRF_TOKEN} });
            } catch(e) {}
        }
        location.reload();
    });

    // Copier l'URL dans le presse-papier
    document.querySelectorAll('.copy-url-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            navigator.clipboard.writeText(this.dataset.url);
            this.textContent = 'Copie !';
            setTimeout(() => { this.textContent = 'Copier URL'; }, 1500);
        });
    });
    </script>
    <?php
    admin_layout_end();
}

// ── Suppression d'un média + ses variantes + métadonnées DB ──
function delete_media_file(string $fileUrl): bool {
    $realUpload = realpath(UPLOAD_DIR);
    if (!$realUpload) return false;

    $fullPath = realpath(__DIR__ . '/' . ltrim($fileUrl, '/'));
    if ($fullPath === false || strpos($fullPath, $realUpload . '/') !== 0 || !is_file($fullPath)) {
        return false;
    }

    // Supprimer les variantes générées (_thumb.webp, _medium.webp, _large.webp)
    $base = preg_replace('/\.\w+$/', '', $fullPath);
    foreach (['_thumb.webp', '_medium.webp', '_large.webp'] as $suffix) {
        $variant = $base . $suffix;
        if (file_exists($variant)) unlink($variant);
    }

    // Supprimer l'original
    unlink($fullPath);

    // Nettoyer la table image_meta
    try {
        $db = DB::get();
        $db->prepare("DELETE FROM image_meta WHERE url = :url")->execute([':url' => $fileUrl]);
    } catch (Exception $e) { /* pas grave */ }

    return true;
}

function admin_delete_media() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=medias'); exit; }

    $file = $_POST['file'] ?? '';
    delete_media_file($file);

    header('Location: admin.php?action=medias');
    exit;
}

// ── Suppression en masse — pour le grand ménage ──
function admin_bulk_delete_media() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=medias'); exit; }

    $filesJson = $_POST['files'] ?? '[]';
    $files = json_decode($filesJson, true);
    if (!is_array($files)) { header('Location: admin.php?action=medias'); exit; }

    foreach ($files as $fileUrl) {
        if (is_string($fileUrl)) {
            delete_media_file($fileUrl);
        }
    }

    header('Location: admin.php?action=medias');
    exit;
}

// ── Optimisation rétroactive des images existantes ──
function admin_optimize_medias() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=medias'); exit; }

    $uploadDir = UPLOAD_DIR;
    $variantPattern = '/_(?:thumb|medium|large)\.\w+$/';
    $extToMime = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
    $count = 0;

    // Scanner tous les originaux
    $allFiles = [];
    if (is_dir($uploadDir)) {
        $rootFiles = glob($uploadDir . '*.{jpg,jpeg,png,gif,webp}', GLOB_BRACE) ?: [];
        foreach ($rootFiles as $f) {
            if (preg_match($variantPattern, basename($f))) continue;
            $allFiles[] = ['path' => $f, 'url' => UPLOAD_URL . basename($f)];
        }
        $dirs = glob($uploadDir . '*', GLOB_ONLYDIR) ?: [];
        foreach ($dirs as $dir) {
            $subFiles = glob($dir . '/*.{jpg,jpeg,png,gif,webp}', GLOB_BRACE) ?: [];
            $subName = basename($dir);
            foreach ($subFiles as $f) {
                if (preg_match($variantPattern, basename($f))) continue;
                $allFiles[] = ['path' => $f, 'url' => UPLOAD_URL . $subName . '/' . basename($f)];
            }
        }
    }

    foreach ($allFiles as $f) {
        // Déjà optimisée ? On passe
        if (img_meta_get($f['url'])) continue;

        // Détecter le MIME à partir de l'extension validée
        $ext = strtolower(pathinfo($f['path'], PATHINFO_EXTENSION));
        $mime = $extToMime[$ext] ?? null;
        if (!$mime) continue;

        $meta = img_process($f['path'], $mime, $f['url']);
        if ($meta && isset($meta['width'])) {
            img_meta_save($f['url'], $meta);
            $count++;
        }
    }

    header('Location: admin.php?action=medias&optimized=' . $count);
    exit;
}

// ══════════════════════════════════════
// PARAMÈTRES — les trucs editables sans toucher au code
// ══════════════════════════════════════
function admin_settings() {
    $saved = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
        setting_save('site_name', trim($_POST['site_name'] ?? ''));
        setting_save('site_description', trim($_POST['site_description'] ?? ''));
        setting_save('footer_text', trim($_POST['footer_text'] ?? ''));
        if (!empty($_POST['reset_preview_token'])) {
            setting_save('preview_secret', bin2hex(random_bytes(16)));
        }
        page_cache_clear();
        $saved = true;
    }

    admin_layout_start('Parametres', 'settings');
    ?>
    <div class="admin-topbar"><h1>Parametres</h1></div>
    <?php if ($saved): ?>
    <div class="alert alert-success">Parametres sauvegardes !</div>
    <?php endif; ?>
    <div class="card">
        <form method="post">
            <?= csrf_field() ?>
            <div class="form-group">
                <label>Nom du site</label>
                <input type="text" name="site_name" value="<?= escape(setting('site_name')) ?>" placeholder="<?= escape(SITE_NAME) ?>">
                <div class="form-hint">Vide = valeur de config.php (<?= escape(SITE_NAME) ?>)</div>
            </div>
            <div class="form-group">
                <label>Description / sous-titre</label>
                <textarea name="site_description" rows="2" placeholder="<?= escape(SITE_DESCRIPTION) ?>"><?= escape(setting('site_description')) ?></textarea>
                <div class="form-hint">Affichee sous le titre sur la page d'accueil</div>
            </div>
            <div class="form-group">
                <label>Texte supplementaire dans le footer</label>
                <input type="text" name="footer_text" value="<?= escape(setting('footer_text')) ?>" placeholder="Ex: Tous droits reserves">
            </div>
            <div class="form-group" style="margin-top:16px;">
                <label>Token de previsualisation des brouillons</label>
                <code style="display:block; background:#f5f5f5; padding:8px 12px; border-radius:6px; font-size:12px; color:#666; margin-bottom:8px; word-break:break-all;"><?= escape(preview_secret()) ?></code>
                <label style="font-size:13px; color:#888; display:flex; align-items:center; gap:8px; cursor:pointer;">
                    <input type="checkbox" name="reset_preview_token" value="1">
                    Regenerer le token (invalide les anciens liens de previsualisation)
                </label>
                <div class="form-hint">Inclus automatiquement dans les boutons "Apercu brouillon" de l'editeur</div>
            </div>

            <div style="margin-top:24px; padding-top:20px; border-top:1px solid #f0f0f0;">
                <p style="font-size:13px; color:#999; margin-bottom:12px;">Autres parametres dans <code>config.php</code> :</p>
                <ul style="margin:0 0 0 20px; color:#888; font-size:13px; line-height:2.2;">
                    <li><strong>ADMIN_PASSWORD</strong> — Mot de passe admin</li>
                    <li><strong>SITE_URL</strong> — URL du site (SEO)</li>
                    <li><strong>ARTICLES_PER_PAGE</strong> — Articles par page</li>
                    <li><strong>DEFAULT_OG_IMAGE</strong> — Image Open Graph par defaut</li>
                </ul>
            </div>
            <div style="margin-top:20px;">
                <button type="submit" class="btn btn-primary">Sauvegarder</button>
            </div>
        </form>
    </div>
    <?php
    admin_layout_end();
}

// ══════════════════════════════════════
// CATÉGORIES — pour organiser le bazar
// ══════════════════════════════════════
function admin_categories() {
    global $db;

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
        $name = trim($_POST['cat_name'] ?? '');
        $desc = trim($_POST['cat_description'] ?? '');
        if ($name) {
            $slug = slugify($name);
            $db->prepare("INSERT OR IGNORE INTO categories (name, slug, description) VALUES (:name, :slug, :desc)")
                ->execute([':name' => $name, ':slug' => $slug, ':desc' => $desc]);
        }
    }

    $cats = $db->query("
        SELECT c.*, COUNT(a.id) as article_count
        FROM categories c
        LEFT JOIN articles a ON a.category_id = c.id AND a.status = 'published'
        GROUP BY c.id ORDER BY c.name ASC
    ")->fetchAll();

    admin_layout_start('Categories', 'categories');
    ?>
    <div class="admin-topbar"><h1>Categories (<?= count($cats) ?>)</h1></div>

    <div class="card">
        <form method="post" style="display:flex; gap:12px; margin-bottom:24px;">
            <?= csrf_field() ?>
            <input type="text" name="cat_name" placeholder="Nom de la categorie..." style="flex:1; padding:10px 14px; border:1.5px solid #e8e8e8; border-radius:8px; font-size:14px; font-family:inherit;">
            <input type="text" name="cat_description" placeholder="Description (optionnel)" style="flex:1; padding:10px 14px; border:1.5px solid #e8e8e8; border-radius:8px; font-size:14px; font-family:inherit;">
            <button type="submit" class="btn btn-primary">Ajouter</button>
        </form>

        <?php if (empty($cats)): ?>
            <p style="color:#999; text-align:center; padding:30px 0;">Aucune categorie. Cree-en une pour organiser tes articles.</p>
        <?php else: ?>
        <table class="data-table">
            <thead><tr><th>Nom</th><th>Slug</th><th>Articles</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($cats as $c): ?>
                <tr>
                    <td>
                        <strong><?= escape($c['name']) ?></strong>
                        <?php if ($c['description']): ?>
                        <div style="font-size:12px; color:#999; margin-top:2px;"><?= escape($c['description']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="color:#999; font-family:monospace; font-size:12px;"><?= escape($c['slug']) ?></td>
                    <td><?= $c['article_count'] ?></td>
                    <td>
                        <div class="table-actions">
                            <a href="category/<?= escape($c['slug']) ?>" target="_blank">Voir</a>
                            <form method="post" action="admin.php?action=delete-category" style="display:inline;" onsubmit="return confirm('Supprimer cette categorie ?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><button type="submit" class="delete">Suppr.</button></form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php
    admin_layout_end();
}

function admin_delete_category() {
    global $db;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) { header('Location: admin.php?action=categories'); exit; }
    $id = (int)($_POST['id'] ?? 0);
    $db->prepare("UPDATE articles SET category_id = NULL WHERE category_id = :id")->execute([':id' => $id]);
    $db->prepare("DELETE FROM categories WHERE id = :id")->execute([':id' => $id]);
    page_cache_clear();
    header('Location: admin.php?action=categories');
    exit;
}

// ══════════════════════════════════════
// LAYOUT ADMIN — la coquille qui contient tout
// ══════════════════════════════════════
function admin_layout_start(string $title, string $active = '') {
    global $pendingComments;
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <base href="<?= escape(site_url()) ?>/">
    <title><?= escape($title) ?> — Admin</title>
    <link rel="stylesheet" href="<?= css_url() ?>">
    <script>
    // Anti-flash : applique le thème avant le premier rendu
    (function() {
        var t = localStorage.getItem('simpl-theme');
        var dark = t === 'dark' || (!t && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
        if (dark) document.documentElement.classList.add('dark');
    })();
    var CSRF_TOKEN = '<?= csrf_token() ?>';
    </script>
</head>
<body>
<div class="admin-layout">
    <aside class="admin-sidebar">
        <div class="admin-sidebar-logo"><a href="admin.php"><?= escape(site_name()) ?></a></div>
        <a href="admin.php" class="admin-menu-item <?= $active==='dashboard' ? 'active' : '' ?>">Dashboard</a>
        <a href="admin.php?action=articles" class="admin-menu-item <?= $active==='articles' ? 'active' : '' ?>">Articles</a>
        <a href="admin.php?action=comments" class="admin-menu-item <?= $active==='comments' ? 'active' : '' ?>">
            Commentaires
            <?php if ($pendingComments > 0): ?>
            <span class="admin-menu-badge"><?= $pendingComments ?></span>
            <?php endif; ?>
        </a>
        <a href="admin.php?action=tags" class="admin-menu-item <?= $active==='tags' ? 'active' : '' ?>">Tags</a>
        <a href="admin.php?action=categories" class="admin-menu-item <?= $active==='categories' ? 'active' : '' ?>">Categories</a>
        <a href="admin.php?action=medias" class="admin-menu-item <?= $active==='medias' ? 'active' : '' ?>">Medias</a>
        <a href="admin.php?action=settings" class="admin-menu-item <?= $active==='settings' ? 'active' : '' ?>">Parametres</a>
        <div style="flex:1;"></div>
        <div style="padding: 12px 16px; border-top:1px solid #222;">
            <button class="theme-toggle" id="theme-toggle" onclick="simplThemeToggle()" style="width:100%; justify-content:center;">
                <span id="theme-icon"></span>
                <span class="theme-toggle-label" id="theme-label"></span>
            </button>
        </div>
        <a href="index.php" target="_blank" class="admin-menu-item">Voir le blog</a>
        <a href="admin.php?action=logout" class="admin-menu-item">Deconnexion</a>
    </aside>
    <main class="admin-main">
    <?php
}

function admin_layout_end() {
    ?>
    </main>
</div>
<script>
// ── Gestion du thème ──
var THEME_ICONS = { dark: '🌙', light: '☀️', auto: '⚙️' };
var THEME_LABELS = { dark: 'Sombre', light: 'Clair', auto: 'Auto' };

function simplThemeApply(theme) {
    var html = document.documentElement;
    html.classList.remove('dark');
    var isDark = theme === 'dark' || (!theme && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (isDark) html.classList.add('dark');
    var icon  = document.getElementById('theme-icon');
    var label = document.getElementById('theme-label');
    var key   = theme || 'auto';
    if (icon)  icon.textContent  = THEME_ICONS[key];
    if (label) label.textContent = THEME_LABELS[key];
}

function simplThemeToggle() {
    var saved = localStorage.getItem('simpl-theme');
    var next  = !saved ? 'dark' : saved === 'dark' ? 'light' : null;
    if (next) localStorage.setItem('simpl-theme', next);
    else      localStorage.removeItem('simpl-theme');
    simplThemeApply(next);
}

// Init au chargement
simplThemeApply(localStorage.getItem('simpl-theme'));
</script>
</body>
</html>
    <?php
}
