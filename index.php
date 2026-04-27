<?php
/**
 * simpl blog CMS — Frontend public
 *
 * Le fichier qui sert les pages aux visiteurs.
 * Routage maison, zéro framework, zéro dépendance.
 * T'as voulu du simple, t'as du simple.
 */
require_once __DIR__ . '/db.php';
secure_session_start();
DB::init();
enable_gzip();

$db = DB::get();

// ── Routage — un switch/case glorifié, mais ça marche ──
$request = trim($_GET['route'] ?? '', '/');
$parts = explode('/', $request);

// ── Cache HTML — les pages publiques en GET sont mises en cache fichier ──
$cacheKey = null;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['preview'])) {
    if ($request === '' || $request === 'page') {
        $cacheKey = 'home_p' . max(1, (int)($_GET['page'] ?? 1));
    } elseif ($parts[0] === 'article' && isset($parts[1])) {
        $cacheKey = 'article_' . preg_replace('/[^a-z0-9-]/', '', $parts[1]);
    } elseif ($parts[0] === 'tag' && isset($parts[1])) {
        $cacheKey = 'tag_' . preg_replace('/[^a-z0-9-]/', '', $parts[1])
                  . '_p' . max(1, (int)($_GET['page'] ?? 1));
    } elseif ($parts[0] === 'category' && isset($parts[1])) {
        $cacheKey = 'category_' . preg_replace('/[^a-z0-9-]/', '', $parts[1])
                  . '_p' . max(1, (int)($_GET['page'] ?? 1));
    }
}

if ($cacheKey !== null) {
    $cached = page_cache_get($cacheKey);
    if ($cached !== null) {
        // Headers de cache — vérifier ETag avant tout le reste
        $etag = '"' . md5($cacheKey . strlen($cached)) . '"';
        header('Cache-Control: public, max-age=0, must-revalidate');
        header('ETag: ' . $etag);
        header('Vary: Accept-Encoding');
        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            http_response_code(304);
            exit;
        }
        // Pour les articles : on compte quand même la vue même si la page est en cache
        if ($parts[0] === 'article' && isset($parts[1])) {
            $row = $db->prepare("SELECT id FROM articles WHERE slug=:s AND status='published'");
            $row->execute([':s' => $parts[1]]);
            if ($aid = $row->fetchColumn()) {
                $db->prepare("INSERT INTO page_views (article_id, viewed_at, count) VALUES (:id, date('now','localtime'), 1) ON CONFLICT(article_id, viewed_at) DO UPDATE SET count = count + 1")->execute([':id' => $aid]);
                $db->prepare("UPDATE articles SET views = views + 1 WHERE id = :id")->execute([':id' => $aid]);
            }
        }
        echo $cached;
        exit;
    }
    ob_start();
}

if ($request === '' || $request === 'page') {
    show_home();
} elseif ($parts[0] === 'article' && isset($parts[1])) {
    show_article($parts[1]);
} elseif ($parts[0] === 'tag' && isset($parts[1])) {
    show_tag($parts[1]);
} elseif ($parts[0] === 'category' && isset($parts[1])) {
    show_category($parts[1]);
} elseif ($parts[0] === 'search') {
    show_search();
} else {
    show_404();
}

if ($cacheKey !== null && ob_get_level() > 0) {
    $html = ob_get_clean();
    // Pas de cache pour les 404 — sinon un article supprimé reste introuvable à jamais
    if (http_response_code() === 200) {
        page_cache_set($cacheKey, $html);
    }
    echo $html;
}

// ══════════════════════════════════════
// ACCUEIL — la vitrine du bousin
// ══════════════════════════════════════

function show_home() {
    global $db;
    $page = max(1, (int)($_GET['page'] ?? 1));
    $offset = ($page - 1) * ARTICLES_PER_PAGE;

    $total = $db->query("SELECT COUNT(*) FROM articles WHERE status='published'")->fetchColumn();
    $totalPages = (int)ceil($total / ARTICLES_PER_PAGE);

    // Récupère les articles avec leurs tags — une seule requête, on est pas des barbares
    $stmt = $db->prepare("
        SELECT a.*, GROUP_CONCAT(t.name, ',') as tag_names, GROUP_CONCAT(t.slug, ',') as tag_slugs
        FROM articles a
        LEFT JOIN article_tags at2 ON a.id = at2.article_id
        LEFT JOIN tags t ON at2.tag_id = t.id
        WHERE a.status = 'published'
        GROUP BY a.id
        ORDER BY COALESCE(a.published_at, a.created_at) DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':limit', ARTICLES_PER_PAGE, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $articles = $stmt->fetchAll();

    // Les tags utilisés — pour la barre de filtrage
    $tags = $db->query("
        SELECT t.*, COUNT(at2.article_id) as count
        FROM tags t
        JOIN article_tags at2 ON t.id = at2.tag_id
        JOIN articles a ON at2.article_id = a.id AND a.status='published'
        GROUP BY t.id ORDER BY count DESC
    ")->fetchAll();

    $sideCats = get_sidebar_categories();
    $hasSidebar = !empty($sideCats);

    // Preload hero image — le LCP de la page d'accueil
    $heroImg = '';
    if ($page === 1 && !empty($articles[0]['cover_image'])) {
        $heroMeta = img_meta_get($articles[0]['cover_image']);
        $heroImg = $heroMeta['large'] ?? $articles[0]['cover_image'];
    }
    layout_start('Accueil', '', '', $heroImg);
    ?>
    <header class="site-header">
        <div class="container">
            <h1 class="site-title"><a href="index.php"><?= escape(site_name()) ?></a></h1>
            <div class="header-right">
                <form class="search-box" action="index.php" method="get">
                    <input type="hidden" name="route" value="search">
                    <input type="text" name="q" placeholder="Rechercher un article..." value="<?= escape($_GET['q'] ?? '') ?>">
                    <button type="submit">Rechercher</button>
                </form>
            </div>
        </div>
    </header>

    <div class="<?= $hasSidebar ? 'container-wide' : 'container' ?>">
    <?php if ($hasSidebar): ?><div class="site-layout"><div class="site-main"><?php endif; ?>

        <hr class="site-divider">

        <?php if ($tags): ?>
        <div class="tags-bar">
            <a href="index.php" class="tag-pill active">Tous</a>
            <?php foreach ($tags as $tag): ?>
                <a href="<?= tag_url($tag['slug']) ?>" class="tag-pill" style="<?= tag_color($tag['slug']) ?>"><?= escape($tag['name']) ?></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="articles-list">
            <?php if (empty($articles)): ?>
                <p style="color:#999; text-align:center; padding:60px 0;">Aucun article pour le moment.</p>
            <?php endif; ?>

            <?php foreach ($articles as $i => $article):
                $tagNames = $article['tag_names'] ? explode(',', $article['tag_names']) : [];
                $tagSlugs = $article['tag_slugs'] ? explode(',', $article['tag_slugs']) : [];
                $isFeatured = ($i === 0 && $page === 1);
                $hasCover = !empty($article['cover_image']);
            ?>
                <article class="article-card <?= $isFeatured ? 'featured' : '' ?>">
                    <?php if ($hasCover): ?>
                    <div class="article-card-img">
                        <?= img_tag($article['cover_image'], $article['title'], $isFeatured ? '100vw' : '(max-width:768px) 100vw, 50vw', $isFeatured) ?>
                    </div>
                    <?php elseif (!$isFeatured): ?>
                    <div class="article-card-accent" style="--accent-hue:<?= abs(crc32($article['slug'])) % 360 ?>"></div>
                    <?php endif; ?>
                    <div class="article-card-content">
                        <?php if ($tagNames): ?>
                        <div class="article-card-tags">
                            <?php foreach ($tagNames as $k => $tn): ?>
                                <a href="<?= tag_url($tagSlugs[$k]) ?>"><?= escape($tn) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <h2><a href="<?= article_url($article['slug']) ?>"><?= escape($article['title']) ?></a></h2>
                        <p><?= safe_excerpt($article['excerpt'] ?? '', $article['content']) ?></p>
                        <div class="article-card-meta">
                            <span><?= format_date(article_date($article)) ?></span>
                            <span class="dot"></span>
                            <span><?= reading_time($article['content']) ?> min</span>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <?php if ($page > 1): ?>
                <a href="index.php?page=<?= $page - 1 ?>">Precedent</a>
            <?php endif; ?>
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <?php if ($i === $page): ?>
                    <span class="current"><?= $i ?></span>
                <?php else: ?>
                    <a href="index.php?page=<?= $i ?>"><?= $i ?></a>
                <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a href="index.php?page=<?= $page + 1 ?>">Suivant</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    <?php if ($hasSidebar): ?></div><?php render_sidebar($sideCats); ?></div><?php endif; ?>
    </div>
    <?php
    layout_end();
}

// ══════════════════════════════════════
// ARTICLE — le contenu que trois personnes liront
// ══════════════════════════════════════

function show_article(string $slug) {
    global $db;

    // Support preview des brouillons avec token secret
    $isPreview = isset($_GET['preview']) && $_GET['preview'] === preview_secret();
    if ($isPreview) {
        $stmt = $db->prepare("SELECT * FROM articles WHERE slug = :slug AND status IN ('published','draft')");
    } else {
        $stmt = $db->prepare("SELECT * FROM articles WHERE slug = :slug AND status = 'published'");
    }
    $stmt->execute([':slug' => $slug]);
    $article = $stmt->fetch();

    if (!$article) { show_404(); return; }

    // Vues — pas comptées en mode prévisualisation
    if (!$isPreview) {
        $db->prepare("
            INSERT INTO page_views (article_id, viewed_at, count) VALUES (:id, date('now','localtime'), 1)
            ON CONFLICT(article_id, viewed_at) DO UPDATE SET count = count + 1
        ")->execute([':id' => $article['id']]);
        $db->prepare("UPDATE articles SET views = views + 1 WHERE id = :id")->execute([':id' => $article['id']]);
        $article['views']++;
    }

    // Tags de l'article
    $tagsStmt = $db->prepare("SELECT t.* FROM tags t JOIN article_tags at2 ON t.id = at2.tag_id WHERE at2.article_id = :id");
    $tagsStmt->execute([':id' => $article['id']]);
    $tags = $tagsStmt->fetchAll();

    // Articles liés — même catégorie en priorité, puis mêmes tags, puis récents
    $related = [];
    $seen = [$article['id']];

    if ($article['category_id']) {
        $s = $db->prepare("SELECT id, title, slug, excerpt, content, cover_image, published_at, created_at
            FROM articles WHERE status='published' AND id != :id AND category_id = :cat
            ORDER BY COALESCE(published_at, created_at) DESC LIMIT 3");
        $s->execute([':id' => $article['id'], ':cat' => $article['category_id']]);
        foreach ($s->fetchAll() as $r) { $related[] = $r; $seen[] = $r['id']; }
    }

    if (count($related) < 3 && $tags) {
        $tagIds = array_column($tags, 'id');
        $ph = implode(',', array_fill(0, count($tagIds), '?'));
        $exPh = implode(',', array_fill(0, count($seen), '?'));
        $limit = 3 - count($related);
        $s = $db->prepare("SELECT DISTINCT a.id, a.title, a.slug, a.excerpt, a.content, a.cover_image, a.published_at, a.created_at
            FROM articles a JOIN article_tags at2 ON a.id = at2.article_id
            WHERE a.status='published' AND at2.tag_id IN ($ph) AND a.id NOT IN ($exPh)
            ORDER BY COALESCE(a.published_at, a.created_at) DESC LIMIT $limit");
        $s->execute(array_merge($tagIds, $seen));
        foreach ($s->fetchAll() as $r) { $related[] = $r; $seen[] = $r['id']; }
    }

    if (count($related) < 3) {
        $remaining = 3 - count($related);
        $exPh = implode(',', array_fill(0, count($seen), '?'));
        $s = $db->prepare("SELECT id, title, slug, excerpt, content, cover_image, published_at, created_at
            FROM articles WHERE status='published' AND id NOT IN ($exPh)
            ORDER BY COALESCE(published_at, created_at) DESC LIMIT $remaining");
        $s->execute($seen);
        foreach ($s->fetchAll() as $r) { $related[] = $r; }
    }

    // Commentaires approuvés
    $commentsStmt = $db->prepare("SELECT * FROM comments WHERE article_id = :id AND status = 'approved' ORDER BY created_at ASC");
    $commentsStmt->execute([':id' => $article['id']]);
    $comments = $commentsStmt->fetchAll();
    $commentCount = count($comments);

    // Soumission de commentaire
    $commentMsg = '';
    if (!$isPreview && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['comment_submit'])) {
        if (verify_csrf()) {
            // Honeypot anti-bot — un champ invisible que seuls les bots remplissent
            $honeypot = trim($_POST['website_url'] ?? '');
            if ($honeypot !== '') {
                // C'est un bot, on fait semblant d'accepter
                $commentMsg = 'success';
            } else {
                $name    = trim($_POST['author_name'] ?? '');
                $email   = trim($_POST['author_email'] ?? '');
                $content = trim($_POST['content'] ?? '');
                if ($name && $content) {
                    $db->prepare("INSERT INTO comments (article_id, author_name, author_email, content) VALUES (:aid, :name, :email, :content)")
                        ->execute([':aid' => $article['id'], ':name' => $name, ':email' => $email, ':content' => $content]);
                    $commentMsg = 'success';
                } else {
                    $commentMsg = 'error';
                }
            }
        }
    }

    $metaDesc = $article['meta_description'] ?: excerpt_from_html($article['content'], 160);

    // Preload cover image pour le LCP de la page article
    $preloadImg = '';
    if (!empty($article['cover_image'])) {
        $artMeta = img_meta_get($article['cover_image']);
        $preloadImg = $artMeta['large'] ?? $article['cover_image'];
    }
    layout_start($article['title'], $metaDesc, $article['cover_image'], $preloadImg);
    ?>
    <?php if ($isPreview && $article['status'] === 'draft'): ?>
    <div class="preview-banner">Apercu brouillon — non visible des visiteurs &nbsp;·&nbsp; <a href="admin.php?action=edit&id=<?= $article['id'] ?>">Modifier</a></div>
    <?php endif; ?>

    <header class="site-header">
        <div class="container">
            <h1 class="site-title"><a href="index.php"><?= escape(site_name()) ?></a></h1>
            <div class="header-right">
                <form class="search-box" action="index.php" method="get">
                    <input type="hidden" name="route" value="search">
                    <input type="text" name="q" placeholder="Rechercher...">
                    <button type="submit">Rechercher</button>
                </form>
            </div>
        </div>
    </header>

    <div class="container">
        <div class="article-hero-wrap <?= $article['cover_image'] ? '' : 'no-cover' ?>">
            <?php if ($article['cover_image']): ?>
                <?= img_tag($article['cover_image'], $article['title'], '100vw', true, 'hero-img') ?>
            <?php endif; ?>
            <div class="article-hero">
                <?php if ($tags): ?>
                <span class="article-hero-tag"><?= escape($tags[0]['name']) ?></span>
                <?php endif; ?>
                <h1><?= escape($article['title']) ?></h1>
                <div class="article-meta-full">
                    <span><?= format_date(article_date($article)) ?></span>
                    <span><?= reading_time($article['content']) ?> min de lecture</span>
                    <?php if (!$isPreview): ?>
                    <span><?= (int)$article['views'] ?> vues</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="article-body">
            <?= render_editorjs($article['content']) ?>
        </div>

        <?php if ($tags): ?>
        <div class="article-tags-section">
            <?php foreach ($tags as $tag): ?>
                <a href="<?= tag_url($tag['slug']) ?>" class="tag-pill" style="<?= tag_color($tag['slug']) ?>"><?= escape($tag['name']) ?></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($related): ?>
        <div class="related-articles">
            <h3 class="related-articles-title">Articles similaires</h3>
            <div class="related-grid">
                <?php foreach ($related as $r): ?>
                <a href="<?= article_url($r['slug']) ?>" class="related-card">
                    <?php if ($r['cover_image']): ?>
                    <div class="related-card-img">
                        <?= img_tag($r['cover_image'], $r['title'], '(max-width:600px) 100vw, 33vw') ?>
                    </div>
                    <?php else: ?>
                    <div class="related-card-accent" style="--accent-hue:<?= abs(crc32($r['slug'])) % 360 ?>"></div>
                    <?php endif; ?>
                    <div class="related-card-body">
                        <div class="related-card-date"><?= format_date(article_date($r)) ?></div>
                        <div class="related-card-title"><?= escape($r['title']) ?></div>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!$isPreview): ?>
        <div class="comments-section">
            <h3>Commentaires (<?= $commentCount ?>)</h3>

            <?php if ($commentMsg === 'success'): ?>
                <div class="comment-success">Merci ! Votre commentaire sera visible apres moderation.</div>
            <?php elseif ($commentMsg === 'error'): ?>
                <div class="alert alert-error">Veuillez remplir votre nom et votre commentaire.</div>
            <?php endif; ?>

            <form class="comment-form" method="post">
                <?= csrf_field() ?>
                <!-- Honeypot anti-bot — invisible pour les humains -->
                <div style="position:absolute;left:-9999px;" aria-hidden="true">
                    <input type="text" name="website_url" tabindex="-1" autocomplete="off">
                </div>
                <div class="form-row">
                    <input type="text" name="author_name" placeholder="Votre nom *" required>
                    <input type="email" name="author_email" placeholder="Votre email (non publie)">
                </div>
                <textarea name="content" placeholder="Votre commentaire... *" required></textarea>
                <button type="submit" name="comment_submit" class="btn btn-primary">Envoyer le commentaire</button>
            </form>

            <?php foreach ($comments as $comment): ?>
            <div class="comment-item">
                <div class="comment-author-line">
                    <div class="comment-avatar"><?= strtoupper(mb_substr($comment['author_name'], 0, 1)) ?></div>
                    <span class="comment-author"><?= escape($comment['author_name']) ?></span>
                    <span class="comment-date">&middot; <?= time_ago($comment['created_at']) ?></span>
                </div>
                <div class="comment-text"><?= nl2br(escape($comment['content'])) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Table des matières flottante — visible uniquement sur grands écrans -->
    <nav class="article-toc" id="article-toc" style="display:none;" aria-label="Table des matières">
        <div class="toc-title">Sommaire</div>
        <ul class="toc-list"></ul>
    </nav>

    <div class="reading-progress" id="reading-progress"></div>
    <script>
    (function() {
        // ── Barre de progression de lecture ──
        const bar = document.getElementById('reading-progress');
        const articleBody = document.querySelector('.article-body');
        if (bar && articleBody) {
            window.addEventListener('scroll', function() {
                const top = articleBody.getBoundingClientRect().top + window.scrollY;
                const pct = Math.min(100, Math.max(0, (window.scrollY - top) / articleBody.offsetHeight * 100));
                bar.style.width = pct + '%';
            }, { passive: true });
        }

        // ── Table des matières ──
        if (!articleBody) return;
        const headings = Array.from(articleBody.querySelectorAll('h2, h3'));
        if (headings.length < 2) return;

        headings.forEach(function(h, i) {
            if (!h.id) h.id = 'section-' + i;
        });

        const toc = document.getElementById('article-toc');
        const list = toc.querySelector('.toc-list');
        headings.forEach(function(h) {
            const li = document.createElement('li');
            li.className = h.tagName === 'H3' ? 'toc-h3' : 'toc-h2';
            const a = document.createElement('a');
            a.href = '#' + h.id;
            a.textContent = h.textContent;
            li.appendChild(a);
            list.appendChild(li);
        });
        toc.style.display = 'block';

        // Surligner la section courante au scroll
        const observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                const link = list.querySelector('a[href="#' + entry.target.id + '"]');
                if (link) link.classList.toggle('active', entry.isIntersecting);
            });
        }, { rootMargin: '-15% 0px -70% 0px' });
        headings.forEach(function(h) { observer.observe(h); });
    })();
    </script>
    <?php
    layout_end();
}

// ══════════════════════════════════════
// TAG — filtrage par étiquette
// ══════════════════════════════════════

function show_tag(string $slug) {
    global $db;

    $tag = $db->prepare("SELECT * FROM tags WHERE slug = :slug");
    $tag->execute([':slug' => $slug]);
    $tag = $tag->fetch();

    if (!$tag) { show_404(); return; }

    $page = max(1, (int)($_GET['page'] ?? 1));
    $offset = ($page - 1) * ARTICLES_PER_PAGE;

    $total = $db->prepare("
        SELECT COUNT(*) FROM articles a
        JOIN article_tags at2 ON a.id = at2.article_id
        WHERE at2.tag_id = :tid AND a.status = 'published'
    ");
    $total->execute([':tid' => $tag['id']]);
    $total = $total->fetchColumn();
    $totalPages = (int)ceil($total / ARTICLES_PER_PAGE);

    $stmt = $db->prepare("
        SELECT a.*, GROUP_CONCAT(t.name, ',') as tag_names, GROUP_CONCAT(t.slug, ',') as tag_slugs
        FROM articles a
        JOIN article_tags at2 ON a.id = at2.article_id
        LEFT JOIN article_tags at3 ON a.id = at3.article_id
        LEFT JOIN tags t ON at3.tag_id = t.id
        WHERE at2.tag_id = :tid AND a.status = 'published'
        GROUP BY a.id ORDER BY COALESCE(a.published_at, a.created_at) DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':tid', $tag['id'], PDO::PARAM_INT);
    $stmt->bindValue(':limit', ARTICLES_PER_PAGE, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $articles = $stmt->fetchAll();

    $allTags = $db->query("
        SELECT t.*, COUNT(at2.article_id) as count
        FROM tags t JOIN article_tags at2 ON t.id = at2.tag_id
        JOIN articles a ON at2.article_id = a.id AND a.status='published'
        GROUP BY t.id ORDER BY count DESC
    ")->fetchAll();

    $sideCats = get_sidebar_categories();
    $hasSidebar = !empty($sideCats);
    layout_start('Tag : ' . $tag['name']);
    ?>
    <header class="site-header">
        <div class="container">
            <h1 class="site-title"><a href="index.php"><?= escape(site_name()) ?></a></h1>
            <div class="header-right">
                <form class="search-box" action="index.php" method="get">
                    <input type="hidden" name="route" value="search">
                    <input type="text" name="q" placeholder="Rechercher...">
                    <button type="submit">Rechercher</button>
                </form>
            </div>
        </div>
    </header>

    <div class="<?= $hasSidebar ? 'container-wide' : 'container' ?>">
    <?php if ($hasSidebar): ?><div class="site-layout"><div class="site-main"><?php endif; ?>

        <hr class="site-divider">

        <div class="tags-bar">
            <a href="index.php" class="tag-pill">Tous</a>
            <?php foreach ($allTags as $t): ?>
                <a href="<?= tag_url($t['slug']) ?>"
                   class="tag-pill <?= $t['id'] === $tag['id'] ? 'active' : '' ?>"
                   style="<?= $t['id'] !== $tag['id'] ? tag_color($t['slug']) : '' ?>"><?= escape($t['name']) ?></a>
            <?php endforeach; ?>
        </div>

        <div class="search-header" style="margin-bottom: 16px;">
            <h1>Tag : <?= escape($tag['name']) ?></h1>
            <p><?= $total ?> article<?= $total > 1 ? 's' : '' ?></p>
        </div>

        <div class="articles-list">
            <?php foreach ($articles as $article):
                $tagNames = $article['tag_names'] ? explode(',', $article['tag_names']) : [];
                $tagSlugs = $article['tag_slugs'] ? explode(',', $article['tag_slugs']) : [];
                $hasCover = !empty($article['cover_image']);
            ?>
                <article class="article-card">
                    <?php if ($hasCover): ?>
                    <div class="article-card-img">
                        <?= img_tag($article['cover_image'], $article['title'], '(max-width:768px) 100vw, 50vw') ?>
                    </div>
                    <?php else: ?>
                    <div class="article-card-accent" style="--accent-hue:<?= abs(crc32($article['slug'])) % 360 ?>"></div>
                    <?php endif; ?>
                    <div class="article-card-content">
                        <?php if ($tagNames): ?>
                        <div class="article-card-tags">
                            <?php foreach ($tagNames as $k => $tn): ?>
                                <a href="<?= tag_url($tagSlugs[$k]) ?>"><?= escape($tn) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <h2><a href="<?= article_url($article['slug']) ?>"><?= escape($article['title']) ?></a></h2>
                        <p><?= safe_excerpt($article['excerpt'] ?? '', $article['content']) ?></p>
                        <div class="article-card-meta">
                            <span><?= format_date(article_date($article)) ?></span>
                            <span class="dot"></span>
                            <span><?= reading_time($article['content']) ?> min</span>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <?php if ($page > 1): ?>
                <a href="<?= tag_url($tag['slug']) ?>?page=<?= $page - 1 ?>">Precedent</a>
            <?php endif; ?>
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <?php if ($i === $page): ?>
                    <span class="current"><?= $i ?></span>
                <?php else: ?>
                    <a href="<?= tag_url($tag['slug']) ?>?page=<?= $i ?>"><?= $i ?></a>
                <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a href="<?= tag_url($tag['slug']) ?>?page=<?= $page + 1 ?>">Suivant</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    <?php if ($hasSidebar): ?></div><?php render_sidebar($sideCats); ?></div><?php endif; ?>
    </div>
    <?php
    layout_end();
}

// ══════════════════════════════════════
// RECHERCHE — FTS5 fait le taf
// ══════════════════════════════════════

function show_search() {
    global $db;
    $q = trim($_GET['q'] ?? '');

    $articles = [];
    if ($q) {
        // Nettoyer les caractères spéciaux FTS5 pour éviter injections et erreurs
        $clean = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $q);
        $words = array_filter(explode(' ', trim($clean)));
        if (!empty($words)) {
            $searchTerm = implode('* ', $words) . '*';
            try {
                $stmt = $db->prepare("
                    SELECT a.*, GROUP_CONCAT(t.name, ',') as tag_names, GROUP_CONCAT(t.slug, ',') as tag_slugs
                    FROM articles a
                    JOIN articles_fts ON articles_fts.rowid = a.id
                    LEFT JOIN article_tags at2 ON a.id = at2.article_id
                    LEFT JOIN tags t ON at2.tag_id = t.id
                    WHERE articles_fts MATCH :q AND a.status = 'published'
                    GROUP BY a.id
                    ORDER BY rank
                    LIMIT 50
                ");
                $stmt->execute([':q' => $searchTerm]);
                $articles = $stmt->fetchAll();
            } catch (Exception $e) {
                $articles = [];
            }
        }
    }

    $sideCats = get_sidebar_categories();
    $hasSidebar = !empty($sideCats);
    layout_start('Recherche : ' . $q);
    ?>
    <header class="site-header">
        <div class="container">
            <h1 class="site-title"><a href="index.php"><?= escape(site_name()) ?></a></h1>
            <div class="header-right">
                <form class="search-box" action="index.php" method="get">
                    <input type="hidden" name="route" value="search">
                    <input type="text" name="q" placeholder="Rechercher..." value="<?= escape($q) ?>">
                    <button type="submit">Rechercher</button>
                </form>
            </div>
        </div>
    </header>

    <div class="<?= $hasSidebar ? 'container-wide' : 'container' ?>">
    <?php if ($hasSidebar): ?><div class="site-layout"><div class="site-main"><?php endif; ?>

        <hr class="site-divider">
        <div class="search-header">
            <h1>Resultats pour &laquo; <?= escape($q) ?> &raquo;</h1>
            <p><?= count($articles) ?> resultat<?= count($articles) > 1 ? 's' : '' ?></p>
        </div>

        <div class="articles-list">
            <?php if (empty($articles) && $q): ?>
                <p style="color:#999; text-align:center; padding:60px 0;">Aucun resultat trouve.</p>
            <?php endif; ?>

            <?php foreach ($articles as $article):
                $tagNames = $article['tag_names'] ? explode(',', $article['tag_names']) : [];
                $tagSlugs = $article['tag_slugs'] ? explode(',', $article['tag_slugs']) : [];
                $hasCover = !empty($article['cover_image']);
            ?>
                <article class="article-card">
                    <?php if ($hasCover): ?>
                    <div class="article-card-img">
                        <?= img_tag($article['cover_image'], $article['title'], '(max-width:768px) 100vw, 50vw') ?>
                    </div>
                    <?php else: ?>
                    <div class="article-card-accent" style="--accent-hue:<?= abs(crc32($article['slug'])) % 360 ?>"></div>
                    <?php endif; ?>
                    <div class="article-card-content">
                        <?php if ($tagNames): ?>
                        <div class="article-card-tags">
                            <?php foreach ($tagNames as $k => $tn): ?>
                                <a href="<?= tag_url($tagSlugs[$k]) ?>"><?= escape($tn) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <h2><a href="<?= article_url($article['slug']) ?>"><?= escape($article['title']) ?></a></h2>
                        <p><?= safe_excerpt($article['excerpt'] ?? '', $article['content']) ?></p>
                        <div class="article-card-meta">
                            <span><?= format_date(article_date($article)) ?></span>
                            <span class="dot"></span>
                            <span><?= reading_time($article['content']) ?> min</span>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

    <?php if ($hasSidebar): ?></div><?php render_sidebar($sideCats); ?></div><?php endif; ?>
    </div>
    <?php
    layout_end();
}

// ══════════════════════════════════════
// CATÉGORIE — filtrage par catégorie
// ══════════════════════════════════════

function show_category(string $slug) {
    global $db;

    $cat = $db->prepare("SELECT * FROM categories WHERE slug = :slug");
    $cat->execute([':slug' => $slug]);
    $cat = $cat->fetch();

    if (!$cat) { show_404(); return; }

    $page = max(1, (int)($_GET['page'] ?? 1));
    $offset = ($page - 1) * ARTICLES_PER_PAGE;

    $total = $db->prepare("SELECT COUNT(*) FROM articles WHERE category_id = :cid AND status = 'published'");
    $total->execute([':cid' => $cat['id']]);
    $total = $total->fetchColumn();
    $totalPages = (int)ceil($total / ARTICLES_PER_PAGE);

    $stmt = $db->prepare("
        SELECT a.*, GROUP_CONCAT(t.name, ',') as tag_names, GROUP_CONCAT(t.slug, ',') as tag_slugs
        FROM articles a
        LEFT JOIN article_tags at2 ON a.id = at2.article_id
        LEFT JOIN tags t ON at2.tag_id = t.id
        WHERE a.category_id = :cid AND a.status = 'published'
        GROUP BY a.id ORDER BY COALESCE(a.published_at, a.created_at) DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':cid', $cat['id'], PDO::PARAM_INT);
    $stmt->bindValue(':limit', ARTICLES_PER_PAGE, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $articles = $stmt->fetchAll();

    $sideCats = get_sidebar_categories();
    $hasSidebar = !empty($sideCats);
    layout_start($cat['name']);
    ?>
    <header class="site-header">
        <div class="container">
            <h1 class="site-title"><a href="index.php"><?= escape(site_name()) ?></a></h1>
            <div class="header-right">
                <form class="search-box" action="index.php" method="get">
                    <input type="hidden" name="route" value="search">
                    <input type="text" name="q" placeholder="Rechercher...">
                    <button type="submit">Rechercher</button>
                </form>
            </div>
        </div>
    </header>

    <div class="<?= $hasSidebar ? 'container-wide' : 'container' ?>">
    <?php if ($hasSidebar): ?><div class="site-layout"><div class="site-main"><?php endif; ?>

        <hr class="site-divider">
        <div class="search-header" style="margin-bottom:16px;">
            <h1><?= escape($cat['name']) ?></h1>
            <p><?= $cat['description'] ? escape($cat['description']) : ($total . ' article' . ($total > 1 ? 's' : '')) ?></p>
        </div>

        <div class="articles-list">
            <?php if (empty($articles)): ?>
                <p style="color:#999; text-align:center; padding:60px 0;">Aucun article dans cette categorie.</p>
            <?php endif; ?>
            <?php foreach ($articles as $article):
                $tagNames = $article['tag_names'] ? explode(',', $article['tag_names']) : [];
                $tagSlugs = $article['tag_slugs'] ? explode(',', $article['tag_slugs']) : [];
                $hasCover = !empty($article['cover_image']);
            ?>
                <article class="article-card">
                    <?php if ($hasCover): ?>
                    <div class="article-card-img">
                        <?= img_tag($article['cover_image'], $article['title'], '(max-width:768px) 100vw, 50vw') ?>
                    </div>
                    <?php else: ?>
                    <div class="article-card-accent" style="--accent-hue:<?= abs(crc32($article['slug'])) % 360 ?>"></div>
                    <?php endif; ?>
                    <div class="article-card-content">
                        <?php if ($tagNames): ?>
                        <div class="article-card-tags">
                            <?php foreach ($tagNames as $k => $tn): ?>
                                <a href="<?= tag_url($tagSlugs[$k]) ?>"><?= escape($tn) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <h2><a href="<?= article_url($article['slug']) ?>"><?= escape($article['title']) ?></a></h2>
                        <p><?= safe_excerpt($article['excerpt'] ?? '', $article['content']) ?></p>
                        <div class="article-card-meta">
                            <span><?= format_date(article_date($article)) ?></span>
                            <span class="dot"></span>
                            <span><?= reading_time($article['content']) ?> min</span>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <?php if ($page > 1): ?>
                <a href="<?= category_url($cat['slug']) ?>?page=<?= $page - 1 ?>">Precedent</a>
            <?php endif; ?>
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <?php if ($i === $page): ?>
                    <span class="current"><?= $i ?></span>
                <?php else: ?>
                    <a href="<?= category_url($cat['slug']) ?>?page=<?= $i ?>"><?= $i ?></a>
                <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a href="<?= category_url($cat['slug']) ?>?page=<?= $page + 1 ?>">Suivant</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    <?php if ($hasSidebar): ?></div><?php render_sidebar($sideCats, (int)$cat['id']); ?></div><?php endif; ?>
    </div>
    <?php
    layout_end();
}

// ══════════════════════════════════════
// 404 — t'es perdu mon gars
// ══════════════════════════════════════

function show_404() {
    http_response_code(404);
    layout_start('Page introuvable');
    ?>
    <div class="not-found">
        <h1>404</h1>
        <p>Cette page n'existe pas.</p>
        <p style="margin-top:20px;"><a href="index.php" class="btn btn-outline">Retour a l'accueil</a></p>
    </div>
    <?php
    layout_end();
}

// ══════════════════════════════════════
// HELPERS D'URL — pour pas se répéter comme un perroquet
// ══════════════════════════════════════

function article_url(string $slug): string {
    return 'article/' . escape($slug);
}

function tag_url(string $slug): string {
    return 'tag/' . escape($slug);
}

function category_url(string $slug): string {
    return 'category/' . escape($slug);
}

/** Retourne les catégories avec leur nb d'articles publiés */
function get_sidebar_categories(): array {
    global $db;
    try {
        return $db->query("
            SELECT c.*, COUNT(a.id) as article_count
            FROM categories c
            LEFT JOIN articles a ON a.category_id = c.id AND a.status = 'published'
            GROUP BY c.id ORDER BY c.name ASC
        ")->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

/** Affiche la sidebar avec la liste des catégories */
function render_sidebar(array $cats, ?int $activeCatId = null): void {
    if (empty($cats)) return;
    ?>
    <aside class="site-sidebar">
        <div class="sidebar-widget">
            <h3 class="sidebar-widget-title">Cat&eacute;gories</h3>
            <ul class="sidebar-categories">
                <?php foreach ($cats as $cat): ?>
                <li class="sidebar-cat-item">
                    <a href="<?= category_url($cat['slug']) ?>"
                       class="sidebar-cat-link <?= $activeCatId === (int)$cat['id'] ? 'active' : '' ?>">
                        <span><?= escape($cat['name']) ?></span>
                        <span class="sidebar-cat-count"><?= (int)$cat['article_count'] ?></span>
                    </a>
                    <a href="rss.php?category=<?= escape($cat['slug']) ?>" class="sidebar-rss-link" title="RSS <?= escape($cat['name']) ?>">RSS</a>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </aside>
    <?php
}

// ══════════════════════════════════════
// LAYOUT — le HTML qui emballe tout ce bordel
// ══════════════════════════════════════

function layout_start(string $title = '', string $description = '', string $ogImage = '', string $preloadImg = '') {
    $siteName = site_name();
    $pageTitle = $title ? $title . ' — ' . $siteName : $siteName;
    $description = $description ?: site_desc();
    $ogImage = $ogImage ?: DEFAULT_OG_IMAGE;
    $url = site_url() . '/' . ltrim($_SERVER['REQUEST_URI'] ?? '', '/');
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <base href="<?= escape(site_url()) ?>/">
    <title><?= escape($pageTitle) ?></title>
    <meta name="description" content="<?= escape($description) ?>">

    <!-- Open Graph -->
    <meta property="og:title" content="<?= escape($title ?: $siteName) ?>">
    <meta property="og:description" content="<?= escape($description) ?>">
    <meta property="og:type" content="article">
    <meta property="og:url" content="<?= escape($url) ?>">
    <?php if ($ogImage): ?>
    <meta property="og:image" content="<?= escape($ogImage) ?>">
    <?php endif; ?>

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= escape($title ?: $siteName) ?>">
    <meta name="twitter:description" content="<?= escape($description) ?>">

    <?php if ($preloadImg): ?>
    <link rel="preload" as="image" href="<?= escape($preloadImg) ?>">
    <?php endif; ?>
    <link rel="preload" as="font" type="font/woff2" href="<?= escape(site_url()) ?>/assets/fonts/inter-latin.woff2" crossorigin>

    <!-- Critical CSS inline — first paint sans attendre le fichier complet -->
    <style><?= critical_css() ?></style>
    <!-- Full stylesheet async — se charge sans bloquer le rendu -->
    <link rel="preload" href="<?= css_url() ?>" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link rel="stylesheet" href="<?= css_url() ?>"></noscript>
    <link rel="alternate" type="application/rss+xml" title="<?= escape($siteName) ?>" href="rss.php">
    <script>
    (function() {
        var t = localStorage.getItem('simpl-theme');
        var dark = t === 'dark' || (!t && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
        if (dark) document.documentElement.classList.add('dark');
    })();
    </script>
</head>
<body>
    <?php
}

function layout_end() {
    $footerText = setting('footer_text');
    ?>
    <footer class="site-footer">
        <div class="footer-main">
            <span><?= escape(site_name()) ?> &copy; <?= date('Y') ?></span>
            <span class="footer-sep">&mdash;</span>
            <a href="rss.php">RSS</a>
            <?php if ($footerText): ?>
            <span class="footer-sep">&mdash;</span>
            <span><?= escape($footerText) ?></span>
            <?php endif; ?>
            <span class="footer-sep">&mdash;</span>
            <button class="header-theme-toggle" id="theme-toggle" onclick="simplThemeToggle()">
                <span id="theme-icon"></span><span class="tlabel" id="theme-label"></span>
            </button>
        </div>
    </footer>
    <!-- Generated in <?= generation_time() ?> -->
<script>
var THEME_ICONS  = { dark: '🌙', light: '☀️', auto: '⚙️' };
var THEME_LABELS = { dark: 'Sombre', light: 'Clair', auto: 'Auto' };

function simplThemeApply(theme) {
    document.documentElement.classList.remove('dark');
    var isDark = theme === 'dark' || (!theme && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (isDark) document.documentElement.classList.add('dark');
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

simplThemeApply(localStorage.getItem('simpl-theme'));
</script>
</body>
</html>
    <?php
}
