<?php
/**
 * simpl blog CMS — Couche base de données
 *
 * Tout le bordel SQLite est ici. Schéma, helpers, et les fonctions
 * utilitaires dont tout le monde se sert sans jamais dire merci.
 */

require_once __DIR__ . '/config.php';

class DB {
    private static ?PDO $pdo = null;
    private const SCHEMA_VERSION = 'v4';

    /**
     * Retourne la connexion PDO. La crée si elle existe pas encore,
     * parce que le lazy loading c'est pas que pour les fainéants.
     */
    public static function get(): PDO {
        if (self::$pdo === null) {
            $dir = dirname(DB_PATH);
            if (!is_dir($dir)) mkdir($dir, 0755, true);

            self::$pdo = new PDO('sqlite:' . DB_PATH, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            // WAL mode parce qu'on est pas des sauvages
            self::$pdo->exec('PRAGMA journal_mode=WAL');
            self::$pdo->exec('PRAGMA foreign_keys=ON');
        }
        return self::$pdo;
    }

    /**
     * Crée les tables si elles existent pas.
     * Oui, on fait ça à chaque requête. Non, c'est pas grave.
     * SQLite s'en branle, IF NOT EXISTS c'est quasi gratuit.
     */
    public static function init(): void {
        $marker = dirname(DB_PATH) . '/.schema_' . self::SCHEMA_VERSION;
        if (file_exists($marker)) return;

        $db = self::get();

        // La table principale — là où tes chefs-d'oeuvre littéraires atterrissent
        $db->exec("CREATE TABLE IF NOT EXISTS articles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            slug TEXT UNIQUE NOT NULL,
            content TEXT NOT NULL DEFAULT '',
            excerpt TEXT NOT NULL DEFAULT '',
            cover_image TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','published')),
            meta_description TEXT DEFAULT '',
            views INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
            updated_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
            published_at DATETIME DEFAULT NULL
        )");

        // Tags — parce que ranger ses articles c'est la base, merde
        $db->exec("CREATE TABLE IF NOT EXISTS tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL,
            slug TEXT UNIQUE NOT NULL
        )");

        // La table de liaison, le mal nécessaire du many-to-many
        $db->exec("CREATE TABLE IF NOT EXISTS article_tags (
            article_id INTEGER NOT NULL,
            tag_id INTEGER NOT NULL,
            PRIMARY KEY (article_id, tag_id),
            FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE,
            FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
        )");

        // Les avis des gens sur internet — source infinie de joie
        $db->exec("CREATE TABLE IF NOT EXISTS comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            article_id INTEGER NOT NULL,
            author_name TEXT NOT NULL,
            author_email TEXT DEFAULT '',
            content TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected')),
            created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE
        )");

        // Compteur de vues par jour — pour flatter ton ego avec des stats
        $db->exec("CREATE TABLE IF NOT EXISTS page_views (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            article_id INTEGER NOT NULL,
            viewed_at DATE NOT NULL DEFAULT (date('now','localtime')),
            count INTEGER NOT NULL DEFAULT 1,
            UNIQUE(article_id, viewed_at),
            FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE
        )");

        // Settings — clé/valeur pour les trucs configurables depuis l'admin
        $db->exec("CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT
        )");

        // Catégories — pour ranger les articles qui se ressemblent
        $db->exec("CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL,
            slug TEXT UNIQUE NOT NULL,
            description TEXT NOT NULL DEFAULT ''
        )");

        // Métadonnées images — tailles générées, placeholder blur, dimensions
        $db->exec("CREATE TABLE IF NOT EXISTS image_meta (
            url TEXT PRIMARY KEY,
            meta_json TEXT NOT NULL
        )");

        // FTS5 — la recherche full-text, le truc le plus cool de SQLite
        // et personne s'en rend compte
        $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS articles_fts USING fts5(
            title, content, excerpt,
            content=articles,
            content_rowid=id,
            tokenize='unicode61'
        )");

        // Triggers pour garder l'index FTS synchronisé.
        // Si tu touches à ces triggers, t'as intérêt à savoir ce que tu fais.
        $db->exec("CREATE TRIGGER IF NOT EXISTS articles_ai AFTER INSERT ON articles BEGIN
            INSERT INTO articles_fts(rowid, title, content, excerpt)
            VALUES (new.id, new.title, new.content, new.excerpt);
        END");

        $db->exec("CREATE TRIGGER IF NOT EXISTS articles_ad AFTER DELETE ON articles BEGIN
            INSERT INTO articles_fts(articles_fts, rowid, title, content, excerpt)
            VALUES ('delete', old.id, old.title, old.content, old.excerpt);
        END");

        $db->exec("CREATE TRIGGER IF NOT EXISTS articles_au AFTER UPDATE ON articles BEGIN
            INSERT INTO articles_fts(articles_fts, rowid, title, content, excerpt)
            VALUES ('delete', old.id, old.title, old.content, old.excerpt);
            INSERT INTO articles_fts(rowid, title, content, excerpt)
            VALUES (new.id, new.title, new.content, new.excerpt);
        END");

        // Index — parce que scanner toute la table à chaque requête c'est pour les masochistes
        $db->exec("CREATE INDEX IF NOT EXISTS idx_articles_status ON articles(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_articles_slug ON articles(slug)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_comments_article ON comments(article_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_comments_status ON comments(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_page_views_date ON page_views(viewed_at)");

        // Migrations douces — ALTER TABLE en SQLite, c'est un calvaire
        try {
            $db->query("SELECT published_at FROM articles LIMIT 1");
        } catch (Exception $e) {
            $db->exec("ALTER TABLE articles ADD COLUMN published_at DATETIME DEFAULT NULL");
        }
        try {
            $db->query("SELECT category_id FROM articles LIMIT 1");
        } catch (Exception $e) {
            $db->exec("ALTER TABLE articles ADD COLUMN category_id INTEGER DEFAULT NULL");
        }

        touch($marker);
    }
}

// ══════════════════════════════════════
// Helpers — le couteau suisse du pauvre
// ══════════════════════════════════════

/**
 * Transforme n'importe quelle chaîne en slug propre.
 * Gère les accents, les espaces, et toute la merde Unicode.
 */
function slugify(string $text): string {
    // D'abord on translitère — adieu accents et caractères exotiques
    if (function_exists('transliterator_transliterate')) {
        $text = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
    } else {
        // Fallback pour les hébergeurs qui ont la flemme d'installer intl
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, [
            'à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a',
            'è'=>'e','é'=>'e','ê'=>'e','ë'=>'e',
            'ì'=>'i','í'=>'i','î'=>'i','ï'=>'i',
            'ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o',
            'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u',
            'ý'=>'y','ñ'=>'n','ç'=>'c','œ'=>'oe','æ'=>'ae',
        ]);
    }
    // Les espaces deviennent des tirets, le reste dégage
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

/** Génère un token CSRF — la base de la sécurité, putain */
function csrf_token(): string {
    if (empty($_SESSION[CSRF_TOKEN_NAME])) {
        $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
    }
    return $_SESSION[CSRF_TOKEN_NAME];
}

/** Retourne le champ hidden CSRF pour les formulaires */
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

/** Vérifie le token CSRF — si c'est pas bon, quelqu'un essaie de te niquer */
function verify_csrf(): bool {
    return isset($_POST['csrf']) && hash_equals($_SESSION[CSRF_TOKEN_NAME] ?? '', $_POST['csrf']);
}

/** Est-ce qu'on est connecté en admin ? Simple comme bonjour. */
function is_admin(): bool {
    return !empty($_SESSION['admin_logged_in']);
}

/** Redirige vers le login si t'es pas admin. Dégage. */
function require_admin(): void {
    if (!is_admin()) {
        header('Location: admin.php?action=login');
        exit;
    }
}

/** Démarre la session avec des flags de sécurité stricts */
function secure_session_start(): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    // Expiration côté serveur — SESSION_LIFETIME fait enfin son boulot
    if (isset($_SESSION['_last_activity']) && (time() - $_SESSION['_last_activity']) > SESSION_LIFETIME) {
        $_SESSION = [];
        session_destroy();
        session_start();
    }
    $_SESSION['_last_activity'] = time();
}

/** Retourne une teinte HSL déterministe pour un slug de tag */
function tag_hue(string $slug): int {
    return abs(crc32($slug)) % 360;
}

/** Retourne la valeur de propriété CSS custom pour coloriser un tag pill */
function tag_color(string $slug): string {
    return '--tag-h:' . tag_hue($slug);
}

/** Échappe le HTML — parce que les failles XSS c'est pas un hobby acceptable */
function escape(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

/**
 * Convertit le JSON Editor.js en HTML rendu.
 * Si le contenu n'est pas du JSON valide (articles legacy Quill), retourne tel quel.
 */
function render_editorjs(string $content): string {
    if (empty($content)) return '';

    $data = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE || !isset($data['blocks'])) {
        return $content; // HTML legacy — on touche à rien
    }

    $html = '';
    foreach ($data['blocks'] as $block) {
        $type = $block['type'] ?? '';
        $d    = $block['data'] ?? [];

        switch ($type) {
            case 'paragraph':
                if (isset($d['text'])) $html .= '<p>' . $d['text'] . '</p>';
                break;

            case 'header':
                $l = max(1, min(6, (int)($d['level'] ?? 2)));
                $html .= "<h{$l}>" . ($d['text'] ?? '') . "</h{$l}>";
                break;

            case 'list':
                $tag   = ($d['style'] ?? 'unordered') === 'ordered' ? 'ol' : 'ul';
                $items = $d['items'] ?? [];
                if ($items) {
                    $html .= "<{$tag}>";
                    foreach ($items as $item) {
                        // Support @editorjs/list v1 (string) et v2 (objet avec items imbriqués)
                        if (is_array($item)) {
                            $text = $item['content'] ?? '';
                            $html .= "<li>{$text}";
                            if (!empty($item['items'])) {
                                $html .= "<{$tag}>";
                                foreach ($item['items'] as $sub) {
                                    $subText = is_array($sub) ? ($sub['content'] ?? '') : $sub;
                                    $html .= "<li>{$subText}</li>";
                                }
                                $html .= "</{$tag}>";
                            }
                            $html .= '</li>';
                        } else {
                            $html .= "<li>{$item}</li>";
                        }
                    }
                    $html .= "</{$tag}>";
                }
                break;

            case 'quote':
                $text = $d['text'] ?? '';
                $cap  = $d['caption'] ?? '';
                if ($text) {
                    $html .= '<blockquote>' . $text;
                    if ($cap) $html .= '<cite>' . $cap . '</cite>';
                    $html .= '</blockquote>';
                }
                break;

            case 'code':
                $code = htmlspecialchars($d['code'] ?? '', ENT_QUOTES, 'UTF-8');
                $html .= "<pre><code>{$code}</code></pre>";
                break;

            case 'delimiter':
                $html .= '<hr>';
                break;

            case 'image':
                $url = $d['file']['url'] ?? ($d['url'] ?? '');
                $cap = $d['caption'] ?? '';
                if ($url) {
                    $cls = [];
                    if (!empty($d['stretched']))       $cls[] = 'image-stretched';
                    if (!empty($d['withBackground'])) $cls[] = 'image-background';
                    if (!empty($d['withBorder']))      $cls[] = 'image-border';
                    $clsAttr = $cls ? ' class="' . implode(' ', $cls) . '"' : '';
                    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
                    $safeCap = htmlspecialchars($cap, ENT_QUOTES, 'UTF-8');
                    $html .= "<figure{$clsAttr}><img src=\"{$safeUrl}\" alt=\"{$safeCap}\">";
                    if ($cap) $html .= "<figcaption>{$safeCap}</figcaption>";
                    $html .= '</figure>';
                }
                break;

            case 'embed':
                $embedUrl = htmlspecialchars($d['embed'] ?? '', ENT_QUOTES, 'UTF-8');
                $cap      = htmlspecialchars($d['caption'] ?? '', ENT_QUOTES, 'UTF-8');
                if ($embedUrl) {
                    $html .= '<figure class="embed-block">';
                    $html .= "<iframe src=\"{$embedUrl}\" frameborder=\"0\" allowfullscreen style=\"width:100%;max-width:100%;aspect-ratio:16/9;\"></iframe>";
                    if ($cap) $html .= "<figcaption>{$cap}</figcaption>";
                    $html .= '</figure>';
                }
                break;

            case 'raw':
                $html .= $d['html'] ?? '';
                break;

            case 'table':
                $rows  = $d['content'] ?? [];
                $withH = !empty($d['withHeadings']);
                if ($rows) {
                    $html .= '<table>';
                    foreach ($rows as $i => $row) {
                        if ($withH && $i === 0) {
                            $html .= '<thead><tr>';
                            foreach ($row as $cell) $html .= '<th>' . $cell . '</th>';
                            $html .= '</tr></thead><tbody>';
                        } else {
                            $html .= '<tr>';
                            foreach ($row as $cell) $html .= '<td>' . $cell . '</td>';
                            $html .= '</tr>';
                        }
                    }
                    if ($withH) $html .= '</tbody>';
                    $html .= '</table>';
                }
                break;
        }
    }

    return $html;
}

/**
 * Extrait un résumé propre depuis du HTML ou du JSON Editor.js.
 * Vire toutes les balises, nettoie les espaces, tronque. Terminé.
 */
function excerpt_from_html(string $html, int $length = 200): string {
    // Support JSON Editor.js
    $decoded = json_decode($html, true);
    if (json_last_error() === JSON_ERROR_NONE && isset($decoded['blocks'])) {
        $html = render_editorjs($html);
    }
    $text = strip_tags($html);
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', trim($text));
    if (mb_strlen($text) > $length) {
        $text = mb_substr($text, 0, $length) . '...';
    }
    return $text;
}

/**
 * Prépare un excerpt pour l'affichage — décode les entités HTML
 * avant de ré-encoder proprement, pour éviter le double encodage
 * quand un connard écrit du HTML dans son article.
 */
function safe_excerpt(string $excerpt, string $content = '', int $length = 200): string {
    $text = $excerpt ?: excerpt_from_html($content, $length);
    // Décoder d'abord pour éviter le double encodage
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

/** Estime le temps de lecture. 200 mots/min, on est pas tous des lecteurs de speed. */
function reading_time(string $html): int {
    // Support JSON Editor.js
    $decoded = json_decode($html, true);
    if (json_last_error() === JSON_ERROR_NONE && isset($decoded['blocks'])) {
        $html = render_editorjs($html);
    }
    $words = str_word_count(strip_tags($html));
    return max(1, (int) ceil($words / 200));
}

/** Formate une date en français. Parce que "April 16" c'est moche. */
function format_date(string $date): string {
    $ts = strtotime($date);
    if (!$ts) return $date;
    $months = ['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
    return (int)date('j', $ts) . ' ' . $months[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
}

/** Retourne "il y a X temps" — le format que tout le monde préfère sans l'avouer */
function time_ago(string $date): string {
    $diff = time() - strtotime($date);
    if ($diff < 60) return 'À l\'instant';
    if ($diff < 3600) return (int)($diff / 60) . ' min';
    if ($diff < 86400) return (int)($diff / 3600) . 'h';
    if ($diff < 604800) return (int)($diff / 86400) . 'j';
    return format_date($date);
}

/** Retourne la date d'affichage d'un article (published_at ou created_at) */
function article_date(array $article): string {
    return $article['published_at'] ?? $article['created_at'];
}

/** Le footer avec le temps de génération — pour se la péter */
function generation_time(): string {
    $time = (microtime(true) - PAGE_START_TIME) * 1000;
    if ($time < 1) return 'moins de 1 ms';
    return round($time, 1) . ' ms';
}

// ── Cache HTML ──────────────────────────────────────────────

function page_cache_get(string $key): ?string {
    $file = __DIR__ . '/data/cache/' . $key . '.html';
    return file_exists($file) ? (file_get_contents($file) ?: null) : null;
}

function page_cache_set(string $key, string $html): void {
    $dir = __DIR__ . '/data/cache/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents($dir . $key . '.html', $html, LOCK_EX);
}

function page_cache_clear(): void {
    foreach (glob(__DIR__ . '/data/cache/*.html') ?: [] as $f) {
        @unlink($f);
    }
}

/** Envoie les headers HTTP de cache pour les pages publiques. */
function send_cache_headers(): void {
    // Pages HTML : cache court + revalidation via ETag
    $body = '';
    if (ob_get_level() > 0) {
        $body = ob_get_contents();
    }
    $etag = '"' . md5($_SERVER['REQUEST_URI'] . filemtime(__FILE__)) . '"';
    header('Cache-Control: public, max-age=0, must-revalidate');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime(__FILE__)) . ' GMT');
    header('Vary: Accept-Encoding');

    // 304 Not Modified si le navigateur a la bonne version
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
        http_response_code(304);
        exit;
    }
}

/** Active la compression gzip si le client la supporte. */
function enable_gzip(): void {
    if (!headers_sent() && extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
        ini_set('zlib.output_compression', '1');
    }
}

/** Retourne le CSS critique inline (above-the-fold) pour le premier rendu. */
function critical_css(): string {
    static $cache = null;
    if ($cache !== null) return $cache;
    $file = __DIR__ . '/assets/critical.css';
    if (file_exists($file)) {
        $cache = file_get_contents($file);
    } else {
        // Fallback : reset + layout + header + hero card essentiels
        $cache = '*, *::before, *::after{margin:0;padding:0;box-sizing:border-box}'
            . 'body{font-family:Inter,-apple-system,BlinkMacSystemFont,sans-serif;color:#1a1a1a;background:#f5f5f0;line-height:1.6;-webkit-font-smoothing:antialiased}'
            . 'a{color:inherit;text-decoration:none}img{max-width:100%;height:auto;display:block}'
            . '.container{max-width:1080px;margin:0 auto;padding:0 24px}'
            . '.container-wide{max-width:1080px;margin:0 auto;padding:0 24px}'
            . '.site-layout{display:flex;gap:40px;align-items:flex-start}.site-main{flex:1;min-width:0}'
            . '.site-header{padding:0}.site-header .container{display:flex;align-items:center;justify-content:space-between;padding-top:40px;padding-bottom:40px;border-bottom:2px solid #1a1a1a}'
            . '.site-title{font-family:Inter,sans-serif;font-size:22px;font-weight:800;text-transform:uppercase;letter-spacing:3px}.site-title a{color:inherit}'
            . '.site-divider{border:none;border-top:1px solid #eee;margin:24px 0}'
            . '.articles-list{display:grid;grid-template-columns:1fr 1fr;gap:20px;padding-bottom:60px}'
            . '.article-card{display:flex;flex-direction:column;border-radius:14px;overflow:hidden;background:#fff;border:1px solid #e8e6e0}'
            . '.article-card-content{padding:20px 22px 24px;flex:1;display:flex;flex-direction:column}'
            . '.article-card.featured{grid-column:1/-1;border-radius:16px;overflow:hidden;border:none;position:relative;aspect-ratio:21/9;display:grid}'
            . '.article-card.featured .article-card-img{grid-area:1/1;width:100%;height:100%;aspect-ratio:auto;overflow:hidden}'
            . '.article-card.featured .article-card-content{grid-area:1/1;align-self:end;z-index:3;padding:40px 44px;background:linear-gradient(transparent,rgba(0,0,0,0.6));color:#fff}'
            . '.article-card-img{aspect-ratio:16/10;overflow:hidden;width:100%;flex-shrink:0}.article-card-img img{width:100%;height:100%;object-fit:cover}'
            . '.img-blur-wrap{position:relative;overflow:hidden;background-size:cover;background-position:center}'
            . '.img-blur-wrap img,.img-blur-wrap picture{position:relative;z-index:2;width:100%;height:100%;object-fit:cover}'
            . '.article-card.featured .article-card-img img,.article-card.featured .article-card-img .img-blur-wrap{width:100%;height:100%}'
            . '.search-box{display:flex;align-items:center;background:#eee;border:none;border-radius:8px;padding:10px 16px;gap:8px}'
            . '.search-box input{border:none;outline:none;font-size:14px;font-family:inherit;width:160px;color:#1a1a1a;background:transparent}'
            . '.search-box button{background:none;border:none;cursor:pointer;color:#999;font-size:13px;padding:0;line-height:1;font-family:inherit}'
            . '.header-right{display:flex;align-items:center;gap:12px}'
            . '.site-sidebar{width:220px;flex-shrink:0;position:sticky;top:24px;margin-top:140px}'
            . '.sidebar-widget{background:#fff;border-radius:14px;padding:20px;margin-bottom:16px;border:1px solid #e8e6e0}'
            . 'html.dark body{background:#0f0f0f;color:#e0e0e0}'
            . 'html.dark .article-card{background:#1a1a1a;border-color:#2a2a2a}'
            . 'html.dark .site-header .container{border-bottom-color:#333}'
            . 'html.dark .search-box{background:#222}'
            . 'html.dark .search-box input{color:#e0e0e0}'
            . 'html.dark .sidebar-widget{background:#1a1a1a;border-color:#2a2a2a}';
    }
    return $cache;
}

/** Retourne le chemin CSS (minifié si dispo) avec cache-buster. */
function css_url(): string {
    $min = __DIR__ . '/assets/style.min.css';
    $src = __DIR__ . '/assets/style.css';
    if (file_exists($min) && filemtime($min) >= filemtime($src)) {
        return 'assets/style.min.css?v=' . filemtime($min);
    }
    return 'assets/style.css?v=' . filemtime($src);
}

// ── Settings DB ──────────────────────────────────────────────

/** Lit une valeur depuis la table settings */
function setting(string $key, string $default = ''): string {
    try {
        $stmt = DB::get()->prepare("SELECT value FROM settings WHERE key = :k");
        $stmt->execute([':k' => $key]);
        $val = $stmt->fetchColumn();
        return ($val !== false && $val !== '') ? $val : $default;
    } catch (Exception $e) {
        return $default;
    }
}

/** Enregistre une valeur dans la table settings */
function setting_save(string $key, string $value): void {
    DB::get()->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES (:k, :v)")
        ->execute([':k' => $key, ':v' => $value]);
}

/** Nom du site — DB override > constante config */
function site_name(): string {
    return setting('site_name') ?: SITE_NAME;
}

/** Description du site — DB override > constante config */
function site_desc(): string {
    return setting('site_description') ?: SITE_DESCRIPTION;
}

/** Token secret pour prévisualiser les brouillons. Auto-généré au premier appel. */
function preview_secret(): string {
    $secret = setting('preview_secret');
    if (!$secret) {
        $secret = bin2hex(random_bytes(16));
        setting_save('preview_secret', $secret);
    }
    return $secret;
}

// ══════════════════════════════════════
// IMAGES — Optimisation, WebP, thumbnails, blur-up
// Parce que servir du JPEG 4000px pour une miniature de 200px, c'est criminel.
// ══════════════════════════════════════

/** Tailles de thumbnails générées à l'upload */
define('IMG_SIZES', [
    'thumb'  => 400,   // Cards, sidebar
    'medium' => 800,   // Grille 2 colonnes
    'large'  => 1200,  // Hero, pleine largeur
]);
define('IMG_BLUR_SIZE', 20); // Micro-image pour le placeholder blur-up
define('WEBP_QUALITY', 82);  // Qualité WebP — bon compromis taille/qualité
define('JPEG_QUALITY', 85);

/**
 * Vérifie si GD supporte WebP.
 * Pas la peine de tenter la conversion si le serveur est aux fraises.
 */
function can_webp(): bool {
    return function_exists('imagewebp') && (imagetypes() & IMG_WEBP);
}

/**
 * Crée une resource GD depuis un fichier image.
 * Supporte JPEG, PNG, GIF, WebP.
 * @return resource|false
 */
function img_from_file(string $path, string $mime) {
    $map = [
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png'  => 'imagecreatefrompng',
        'image/gif'  => 'imagecreatefromgif',
        'image/webp' => 'imagecreatefromwebp',
    ];
    $fn = $map[$mime] ?? null;
    return $fn ? @$fn($path) : false;
}

/**
 * Redimensionne une image en gardant le ratio.
 * Retourne la nouvelle resource GD ou false si l'image est plus petite que $maxWidth.
 * @param resource $src
 * @return resource|false
 */
function img_resize($src, int $maxWidth) {
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w <= $maxWidth) return false; // Pas besoin de grossir

    $ratio = $maxWidth / $w;
    $newW = $maxWidth;
    $newH = (int)round($h * $ratio);

    $dst = imagecreatetruecolor($newW, $newH);
    // Préserver la transparence pour les PNG
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
    return $dst;
}

/**
 * Sauvegarde une resource GD en WebP (ou JPEG si WebP pas dispo).
 * Retourne le chemin du fichier écrit.
 * @param resource $img
 */
function img_save($img, string $basePath, string $suffix): string {
    if (can_webp()) {
        $outPath = preg_replace('/\.\w+$/', $suffix . '.webp', $basePath);
        imagewebp($img, $outPath, WEBP_QUALITY);
    } else {
        $outPath = preg_replace('/\.\w+$/', $suffix . '.jpg', $basePath);
        imagejpeg($img, $outPath, JPEG_QUALITY);
    }
    return $outPath;
}

/**
 * Génère le placeholder blur-up : micro-image 20px encodée en base64.
 * Inlinée dans le HTML, pas de requête HTTP supplémentaire.
 * Retourne le data URI.
 */
/** @param resource $src */
function img_blur_placeholder($src): string {
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w < 1 || $h < 1) return ''; // Image corrompue
    $ratio = IMG_BLUR_SIZE / $w;
    $newW = IMG_BLUR_SIZE;
    $newH = max(1, (int)round($h * $ratio));

    $tiny = imagecreatetruecolor($newW, $newH);
    imagecopyresampled($tiny, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);

    ob_start();
    imagejpeg($tiny, null, 30); // Qualité minimale, c'est juste un blur
    $data = ob_get_clean();
    imagedestroy($tiny);

    return 'data:image/jpeg;base64,' . base64_encode($data);
}

/**
 * Pipeline complet d'optimisation d'image.
 * Appelé à l'upload : génère WebP + thumbnails + blur placeholder.
 *
 * Retourne un array avec toutes les URLs générées :
 * [
 *   'original'  => 'uploads/2026-04/img_xxx.jpg',
 *   'large'     => 'uploads/2026-04/img_xxx_large.webp',
 *   'medium'    => 'uploads/2026-04/img_xxx_medium.webp',
 *   'thumb'     => 'uploads/2026-04/img_xxx_thumb.webp',
 *   'blur'      => 'data:image/jpeg;base64,...',
 *   'width'     => 3000,
 *   'height'    => 2000,
 * ]
 */
function img_process(string $filePath, string $mime, string $urlBase): array {
    $src = img_from_file($filePath, $mime);
    if (!$src) {
        return ['original' => $urlBase]; // Fallback : on sert l'original
    }

    $result = [
        'original' => $urlBase,
        'width'    => imagesx($src),
        'height'   => imagesy($src),
    ];

    // Blur placeholder
    $result['blur'] = img_blur_placeholder($src);

    // Thumbnails pour chaque taille
    foreach (IMG_SIZES as $name => $maxWidth) {
        $resized = img_resize($src, $maxWidth);
        if ($resized) {
            $path = img_save($resized, $filePath, '_' . $name);
            // URL relative depuis la racine du site
            $dir = dirname($urlBase);
            $result[$name] = $dir . '/' . basename($path);
            imagedestroy($resized);
        } else {
            // Image plus petite que cette taille — on convertit en WebP si possible
            if (can_webp() && $mime !== 'image/webp') {
                $webpPath = preg_replace('/\.\w+$/', '_' . $name . '.webp', $filePath);
                imagewebp($src, $webpPath, WEBP_QUALITY);
                $dir = dirname($urlBase);
                $result[$name] = $dir . '/' . basename($webpPath);
            } else {
                $result[$name] = $urlBase;
            }
        }
    }

    imagedestroy($src);
    return $result;
}

/**
 * Stocke les métadonnées d'image (tailles, blur) en JSON dans la DB.
 * Table image_meta, indexée par l'URL originale.
 */
function img_meta_save(string $originalUrl, array $meta): void {
    $db = DB::get();
    $db->prepare("
        INSERT OR REPLACE INTO image_meta (url, meta_json) VALUES (:url, :meta)
    ")->execute([':url' => $originalUrl, ':meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
}

/** Récupère les métadonnées d'une image. */
function img_meta_get(string $url): ?array {
    $db = DB::get();
    $stmt = $db->prepare("SELECT meta_json FROM image_meta WHERE url = :url");
    $stmt->execute([':url' => $url]);
    $row = $stmt->fetchColumn();
    return $row ? json_decode($row, true) : null;
}

/**
 * Génère le HTML optimisé pour une image.
 * - <picture> avec source WebP + fallback
 * - srcset pour les différentes tailles
 * - Placeholder blur-up en background
 * - loading="lazy" sauf si $eager = true (hero)
 *
 * $sizes : attribut sizes CSS (ex: "(max-width: 768px) 100vw, 50vw")
 */
function img_tag(string $url, string $alt = '', string $sizes = '100vw', bool $eager = false, string $class = ''): string {
    $meta = img_meta_get($url);

    // Pas de méta ? Fallback simple
    if (!$meta) {
        $loading = $eager ? ' loading="eager"' : ' loading="lazy"';
        $cls = $class ? ' class="' . escape($class) . '"' : '';
        return '<img src="' . escape($url) . '" alt="' . escape($alt) . '"' . $loading . $cls . '>';
    }

    $blur = $meta['blur'] ?? '';
    $w = $meta['width'] ?? '';
    $h = $meta['height'] ?? '';
    $loading = $eager ? 'eager' : 'lazy';
    $cls = $class ? ' ' . escape($class) : '';

    // Construire le srcset WebP
    $srcsetParts = [];
    foreach (IMG_SIZES as $name => $maxWidth) {
        if (isset($meta[$name]) && $meta[$name] !== $url) {
            $srcsetParts[] = escape($meta[$name]) . ' ' . $maxWidth . 'w';
        }
    }
    // Ajouter l'original comme plus grande taille
    if ($w) {
        $srcsetParts[] = escape($meta['large'] ?? $url) . ' ' . $w . 'w';
    }
    $srcset = implode(', ', $srcsetParts);

    // Style blur-up : background flou qui disparaît au chargement
    $blurStyle = $blur ? 'background-image:url(' . $blur . ');background-size:cover;' : '';

    $html = '<div class="img-blur-wrap' . $cls . '" style="' . $blurStyle . '">';
    if ($srcset && can_webp()) {
        $html .= '<picture>';
        $html .= '<source type="image/webp" srcset="' . $srcset . '" sizes="' . escape($sizes) . '">';
        $html .= '<img src="' . escape($meta['medium'] ?? $url) . '" alt="' . escape($alt) . '"';
        $html .= ' loading="' . $loading . '"';
        if ($w && $h) $html .= ' width="' . $w . '" height="' . $h . '"';
        $html .= ' onload="this.parentElement.parentElement.classList.add(\'loaded\')">';
        $html .= '</picture>';
    } else {
        $html .= '<img src="' . escape($meta['medium'] ?? $url) . '" alt="' . escape($alt) . '"';
        $html .= ' loading="' . $loading . '"';
        if ($w && $h) $html .= ' width="' . $w . '" height="' . $h . '"';
        $html .= ' onload="this.parentElement.classList.add(\'loaded\')">';
    }
    $html .= '</div>';
    return $html;
}
