<?php
/**
 * simpl blog CMS — API
 *
 * Le endpoint AJAX pour tout ce qui a besoin de répondre en JSON.
 * Upload, recherche, et peut-être un jour d'autres trucs si on est motivés.
 */
require_once __DIR__ . '/db.php';
secure_session_start();
DB::init();
enable_gzip();

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'upload':  api_upload(); break;
    case 'search':  api_search(); break;
    case 'medias':  api_medias(); break;
    default:        json_response(['error' => 'Action inconnue, t\'es perdu ?'], 400);
}

/** Envoie une réponse JSON et crève le script. Simple. */
function json_response(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Upload d'image.
 * Vérifie le type MIME, la taille, déplace le fichier.
 * Si tu réussis à bypasser ça, bravo, mais c'est ta faute.
 */
function api_upload(): void {
    // Pas admin ? Pas d'upload. Logique élémentaire.
    if (!is_admin()) {
        json_response(['error' => 'Non autorise'], 403);
    }

    // CSRF — parce que sans ça n'importe quel site peut te faire uploader des merdes
    $token = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if ($token !== csrf_token()) {
        json_response(['error' => 'Token CSRF invalide'], 403);
    }

    if (!isset($_FILES['image'])) {
        json_response(['error' => 'Aucun fichier envoye. T\'as oublie quelque chose.'], 400);
    }

    $file = $_FILES['image'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_response(['error' => 'Erreur upload (code: ' . $file['error'] . ')'], 400);
    }

    if ($file['size'] > MAX_UPLOAD_SIZE) {
        json_response(['error' => 'Fichier trop gros (max ' . (MAX_UPLOAD_SIZE / 1024 / 1024) . ' Mo)'], 400);
    }

    // Vérification du type MIME — on fait pas confiance à l'extension
    // SVG dégagé — trop facile d'y planquer du JS, c'est une porte ouverte au XSS
    $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mimeType, $allowed)) {
        json_response(['error' => 'Type de fichier non autorise: ' . $mimeType], 400);
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }

    // Sous-dossier par mois — un minimum d'organisation quand même
    $subDir = date('Y-m');
    $targetDir = UPLOAD_DIR . $subDir . '/';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    // Extension dérivée du MIME validé — on ignore le nom fourni par le client
    $mimeToExt = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];
    $ext = $mimeToExt[$mimeType] ?? 'jpg';
    $filename = uniqid('img_') . '.' . $ext;
    $targetPath = $targetDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        json_response(['error' => 'Erreur sauvegarde fichier'], 500);
    }

    $url = UPLOAD_URL . $subDir . '/' . $filename;

    // Pipeline d'optimisation — WebP + thumbnails + blur placeholder
    $imgMeta = img_process($targetPath, $mimeType, $url);
    img_meta_save($url, $imgMeta);

    // Taille totale des fichiers générés
    $totalSize = $file['size'];

    json_response([
        'success' => true,
        'url' => $url,
        'filename' => $filename,
        'size' => $file['size'],
        'optimized' => $imgMeta,
    ]);
}

/**
 * Recherche via FTS5.
 * Pour l'autocomplétion ou un futur search-as-you-type.
 */
function api_search(): void {
    $q = trim($_GET['q'] ?? '');
    if (!$q) {
        json_response(['results' => []]);
    }

    $db = DB::get();
    // Nettoyer les caractères spéciaux FTS5 pour éviter les injections et les erreurs 500
    $clean = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $q);
    $words = array_filter(explode(' ', trim($clean)));
    if (empty($words)) {
        json_response(['results' => []]);
    }
    $searchTerm = implode('* ', $words) . '*';

    try {
        $stmt = $db->prepare("
            SELECT a.id, a.title, a.slug, a.excerpt, a.cover_image
            FROM articles a
            JOIN articles_fts ON articles_fts.rowid = a.id
            WHERE articles_fts MATCH :q AND a.status = 'published'
            ORDER BY rank LIMIT 8
        ");
        $stmt->execute([':q' => $searchTerm]);
        $results = $stmt->fetchAll();
    } catch (Exception $e) {
        $results = [];
    }

    json_response(['results' => $results]);
}

/**
 * Liste des médias (originaux uniquement) pour le picker dans l'éditeur.
 * Réservé aux admins — pas envie que n'importe qui browse tes images.
 */
function api_medias(): void {
    if (!is_admin()) {
        json_response(['error' => 'Non autorise'], 403);
    }

    $files = [];
    $uploadDir = UPLOAD_DIR;
    $variantPattern = '/_(?:thumb|medium|large)\.\w+$/';

    if (is_dir($uploadDir)) {
        $dirs = glob($uploadDir . '*', GLOB_ONLYDIR) ?: [];
        $rootFiles = glob($uploadDir . '*.{jpg,jpeg,png,gif,webp,svg}', GLOB_BRACE) ?: [];
        foreach ($rootFiles as $f) {
            if (preg_match($variantPattern, basename($f))) continue;
            $files[] = [
                'url' => UPLOAD_URL . basename($f),
                'name' => basename($f),
                'date' => filemtime($f),
            ];
        }
        foreach ($dirs as $dir) {
            $subFiles = glob($dir . '/*.{jpg,jpeg,png,gif,webp,svg}', GLOB_BRACE) ?: [];
            $subName = basename($dir);
            foreach ($subFiles as $f) {
                if (preg_match($variantPattern, basename($f))) continue;
                $files[] = [
                    'url' => UPLOAD_URL . $subName . '/' . basename($f),
                    'name' => basename($f),
                    'date' => filemtime($f),
                ];
            }
        }
    }

    // Enrichir avec les métadonnées (tailles disponibles)
    foreach ($files as &$f) {
        $meta = img_meta_get($f['url']);
        if ($meta) {
            $sizes = [];
            $sizes['original'] = ['url' => $f['url'], 'label' => 'Originale'];
            if (!empty($meta['large']) && $meta['large'] !== $f['url']) {
                $sizes['large'] = ['url' => $meta['large'], 'label' => 'Grande (1200px)'];
            }
            if (!empty($meta['medium']) && $meta['medium'] !== $f['url']) {
                $sizes['medium'] = ['url' => $meta['medium'], 'label' => 'Moyenne (800px)'];
            }
            if (!empty($meta['thumb']) && $meta['thumb'] !== $f['url']) {
                $sizes['thumb'] = ['url' => $meta['thumb'], 'label' => 'Miniature (400px)'];
            }
            $f['sizes'] = $sizes;
            $f['width'] = $meta['width'] ?? null;
            $f['height'] = $meta['height'] ?? null;
        }
    }
    unset($f);

    usort($files, fn($a, $b) => $b['date'] - $a['date']);
    json_response(['files' => $files]);
}
