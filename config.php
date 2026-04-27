<?php
/**
 * simpl blog CMS — Configuration
 *
 * Le seul putain de fichier que t'as besoin de toucher.
 * Si tu casses un truc ici, c'est ton problème, pas le mien.
 */

// ── Le nom de ton blog, faut bien l'appeler quelque chose ──
define('SITE_NAME', 'Mon Blog');
define('SITE_DESCRIPTION', 'Pensées, réflexions et découvertes au fil du temps.');

// ── L'URL, vide = on se démerde tout seul comme des grands ──
define('SITE_URL', ''); // Ex: https://monblog.fr (sans slash final, bordel)

// ── Mot de passe admin — utilise password_hash('ton-mdp', PASSWORD_DEFAULT) pour hasher ──
// Ex: define('ADMIN_PASSWORD', '$2y$12$xxxxx...');  (généré une fois en CLI)
define('ADMIN_PASSWORD', 'changez-moi');

// ── SQLite, parce que configurer MySQL c'est visiblement trop demander ──
define('DB_PATH', __DIR__ . '/data/blog.db');

// ── Uploads, pour tes images que trois pelés verront ──
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('UPLOAD_URL', 'uploads/');
define('MAX_UPLOAD_SIZE', 5 * 1024 * 1024); // 5 Mo — fais pas le malin avec tes BMP de 40 Mo

// ── Pagination — 10 articles, c'est déjà bien généreux ──
define('ARTICLES_PER_PAGE', 10);

// ── SEO, pour faire croire à Google que t'es important ──
define('DEFAULT_OG_IMAGE', '');

// ── Sécurité, le strict minimum syndical ──
define('SESSION_LIFETIME', 86400); // 24h, après tu te reconnectes comme un adulte
define('CSRF_TOKEN_NAME', 'blog_csrf');

// ── Timer — on démarre le chrono ici, pas à la fin comme un stagiaire ──
define('PAGE_START_TIME', microtime(true));

/**
 * Auto-détection de l'URL du site.
 * Parce que remplir une constante soi-même, c'est au-dessus des forces de certains.
 */
function site_url(): string {
    if (SITE_URL) return rtrim(SITE_URL, '/');
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    // Sanitisation du Host header — anti injection de domaine malveillant
    $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $host);
    $path = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
    return $protocol . '://' . $host . $path;
}
