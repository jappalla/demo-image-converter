<?php

/**
 * Image Converter Enterprise — JPG/PNG → WebP
 * Demo PHP con upload, conversione GD, preview, download e batch processing
 */
session_start();

// ── Config ──
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('OUTPUT_DIR', __DIR__ . '/output/');
define('MAX_FILE_SIZE', 10 * 1024 * 1024); // 10 MB
define('ALLOWED_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/bmp']);
define('WEBP_QUALITY', 80);

// Crea cartelle se non esistono
if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0755, true);
if (!is_dir(OUTPUT_DIR)) mkdir(OUTPUT_DIR, 0755, true);

// ── Auto-cleanup: rimuovi file più vecchi di 1 ora ──
$cleanupMaxAge = 3600; // secondi
foreach ([UPLOAD_DIR, OUTPUT_DIR] as $cleanDir) {
    foreach (glob($cleanDir . '*') as $f) {
        if (is_file($f) && basename($f) !== '.htaccess' && (time() - filemtime($f)) > $cleanupMaxAge) {
            @unlink($f);
        }
    }
}

// ── Session init ──
if (!isset($_SESSION['conversions'])) $_SESSION['conversions'] = [];
if (!isset($_SESSION['stats'])) $_SESSION['stats'] = ['total' => 0, 'saved_bytes' => 0];

// ── AJAX Handler ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    // Clear all
    if (isset($_POST['action']) && $_POST['action'] === 'clear') {
        array_map('unlink', glob(UPLOAD_DIR . '*'));
        array_map('unlink', glob(OUTPUT_DIR . '*'));
        $_SESSION['conversions'] = [];
        $_SESSION['stats'] = ['total' => 0, 'saved_bytes' => 0];
        echo json_encode(['success' => true]);
        exit;
    }

    // Delete single
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $id = (int)$_POST['id'];
        if (isset($_SESSION['conversions'][$id])) {
            $c = $_SESSION['conversions'][$id];
            @unlink($c['original_path']);
            @unlink($c['webp_path']);
            $_SESSION['stats']['saved_bytes'] -= $c['saved'];
            $_SESSION['stats']['total']--;
            unset($_SESSION['conversions'][$id]);
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // Convert images
    if (!empty($_FILES['images'])) {
        $results = [];
        $files = $_FILES['images'];

        for ($i = 0; $i < count($files['name']); $i++) {
            if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                $results[] = ['success' => false, 'name' => $files['name'][$i], 'error' => 'Errore upload'];
                continue;
            }

            if ($files['size'][$i] > MAX_FILE_SIZE) {
                $results[] = ['success' => false, 'name' => $files['name'][$i], 'error' => 'File troppo grande (max 10MB)'];
                continue;
            }

            $mime = mime_content_type($files['tmp_name'][$i]);
            if (!in_array($mime, ALLOWED_TYPES)) {
                $results[] = ['success' => false, 'name' => $files['name'][$i], 'error' => 'Formato non supportato'];
                continue;
            }

            $quality = isset($_POST['quality']) ? max(1, min(100, (int)$_POST['quality'])) : WEBP_QUALITY;
            $uid = uniqid('img_', true);
            $ext = pathinfo($files['name'][$i], PATHINFO_EXTENSION);
            $srcPath = UPLOAD_DIR . $uid . '.' . $ext;
            $webpPath = OUTPUT_DIR . $uid . '.webp';

            move_uploaded_file($files['tmp_name'][$i], $srcPath);

            // Convert
            $startTime = microtime(true);
            $img = null;
            switch ($mime) {
                case 'image/jpeg':
                    $img = @imagecreatefromjpeg($srcPath);
                    break;
                case 'image/png':
                    $img = @imagecreatefrompng($srcPath);
                    if ($img) {
                        imagepalettetotruecolor($img);
                        imagealphablending($img, true);
                        imagesavealpha($img, true);
                    }
                    break;
                case 'image/gif':
                    $img = @imagecreatefromgif($srcPath);
                    break;
                case 'image/bmp':
                    $img = @imagecreatefrombmp($srcPath);
                    break;
            }

            if (!$img) {
                $results[] = ['success' => false, 'name' => $files['name'][$i], 'error' => 'Impossibile leggere l\'immagine'];
                @unlink($srcPath);
                continue;
            }

            $ok = imagewebp($img, $webpPath, $quality);
            $elapsed = round((microtime(true) - $startTime) * 1000, 1);
            imagedestroy($img);

            if (!$ok) {
                $results[] = ['success' => false, 'name' => $files['name'][$i], 'error' => 'Errore conversione WebP'];
                @unlink($srcPath);
                continue;
            }

            $origSize = filesize($srcPath);
            $webpSize = filesize($webpPath);
            $saved = $origSize - $webpSize;
            $savedPct = $origSize > 0 ? round(($saved / $origSize) * 100, 1) : 0;
            $dims = @getimagesize($srcPath);

            $convData = [
                'name'          => $files['name'][$i],
                'original_path' => $srcPath,
                'webp_path'     => $webpPath,
                'webp_url'      => 'output/' . basename($webpPath),
                'orig_url'      => 'uploads/' . basename($srcPath),
                'mime'          => $mime,
                'original_size' => $origSize,
                'webp_size'     => $webpSize,
                'saved'         => $saved,
                'saved_pct'     => $savedPct,
                'quality'       => $quality,
                'width'         => $dims[0] ?? 0,
                'height'        => $dims[1] ?? 0,
                'time_ms'       => $elapsed,
                'date'          => date('H:i:s'),
            ];

            $_SESSION['conversions'][] = $convData;
            $_SESSION['stats']['total']++;
            $_SESSION['stats']['saved_bytes'] += $saved;

            $results[] = [
                'success'   => true,
                'name'      => $files['name'][$i],
                'orig_size' => formatBytes($origSize),
                'webp_size' => formatBytes($webpSize),
                'saved_pct' => $savedPct,
                'saved'     => formatBytes($saved),
                'quality'   => $quality,
                'width'     => $dims[0] ?? 0,
                'height'    => $dims[1] ?? 0,
                'time_ms'   => $elapsed,
                'webp_url'  => 'output/' . basename($webpPath),
                'orig_url'  => 'uploads/' . basename($srcPath),
                'date'      => date('H:i:s'),
            ];
        }

        echo json_encode([
            'success' => true,
            'results' => $results,
            'stats'   => [
                'total'       => $_SESSION['stats']['total'],
                'saved_bytes' => formatBytes($_SESSION['stats']['saved_bytes']),
                'saved_raw'   => $_SESSION['stats']['saved_bytes'],
            ]
        ]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Nessun file ricevuto']);
    exit;
}

// ── Download handler ──
if (isset($_GET['download'])) {
    $file = OUTPUT_DIR . basename($_GET['download']);
    if (file_exists($file)) {
        header('Content-Type: image/webp');
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }
}

// ── Helper ──
function formatBytes(int $bytes, int $precision = 2): string
{
    $units = ['B', 'KB', 'MB', 'GB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    return round($bytes / (1 << (10 * $pow)), $precision) . ' ' . $units[$pow];
}

// GD Support check
$gdInfo = function_exists('gd_info') ? gd_info() : [];
$webpSupport = !empty($gdInfo['WebP Support']);
$phpVersion = PHP_VERSION;
?>
<!DOCTYPE html>
<html lang="it" data-bs-theme="dark">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Image Converter — JPG/PNG → WebP</title>
    <meta name="description" content="Converti immagini JPG, PNG e GIF in WebP con riduzione peso fino all'80%. Upload multiplo, anteprima e download. PHP + GD Library.">
    <meta property="og:type" content="website">
    <meta property="og:title" content="Image Converter — JPG/PNG → WebP">
    <meta property="og:description" content="Converti immagini in WebP con riduzione peso fino all'80%. Upload multiplo, anteprima e download batch.">
    <meta property="og:url" content="https://testscript.info/demo/image-converter/">
    <meta property="og:image" content="https://testscript.info/img/cover-image_1080.jpg">
    <meta property="og:site_name" content="testscript.info">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="Image Converter — JPG/PNG → WebP">
    <meta name="twitter:description" content="Converti immagini in WebP con riduzione peso fino all'80%.">
    <meta name="twitter:image" content="https://testscript.info/img/cover-image_1080.jpg">
    <link rel="canonical" href="https://testscript.info/demo/image-converter/">
    <link rel="icon" type="image/svg+xml" href="../favicon.svg">
    <script type="application/ld+json">
        {
            "@context": "https://schema.org",
            "@type": "SoftwareSourceCode",
            "name": "Image Converter — JPG/PNG → WebP",
            "description": "Convertitore enterprise di immagini JPG/PNG in WebP con upload multiplo, anteprima comparativa e regolazione qualità.",
            "url": "https://testscript.info/demo/image-converter/",
            "programmingLanguage": "PHP",
            "runtimePlatform": "PHP 8 + GD Library",
            "author": {
                "@type": "Person",
                "name": "Antonio Trapasso"
            }
        }
    </script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --brand-gradient: linear-gradient(135deg, #10b981, #059669);
            --accent: #10b981;
            --bg: #f8fafb;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', system-ui, sans-serif;
            background: var(--bg);
        }

        .fw-800 {
            font-weight: 800;
        }

        /* ── NAVBAR ── */
        .navbar .brand-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: var(--brand-gradient);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 1.1rem;
        }

        .brand-text {
            font-weight: 800;
            font-size: 1.15rem;
            background: var(--brand-gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        /* ── HERO ── */
        .hero-section {
            background: linear-gradient(135deg, #ecfdf5, #d1fae5);
            padding: 3rem 0 2rem;
        }

        .text-gradient {
            background: var(--brand-gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        /* ── DROPZONE ── */
        .dropzone {
            border: 3px dashed #d1d5db;
            border-radius: 16px;
            padding: 3rem 2rem;
            text-align: center;
            cursor: pointer;
            transition: all .3s ease;
            background: #fff;
            position: relative;
        }

        .dropzone:hover,
        .dropzone.dragover {
            border-color: var(--accent);
            background: #ecfdf5;
            transform: scale(1.01);
        }

        .dropzone.dragover {
            box-shadow: 0 0 0 4px rgba(16, 185, 129, .2);
        }

        .dropzone input[type="file"] {
            position: absolute;
            inset: 0;
            opacity: 0;
            cursor: pointer;
        }

        .dropzone-icon {
            font-size: 3.5rem;
            color: var(--accent);
            opacity: .5;
        }

        /* ── CARDS ── */
        .stat-card {
            background: #fff;
            border-radius: 12px;
            padding: 1.2rem;
            box-shadow: 0 1px 4px rgba(0, 0, 0, .05);
            border: 1px solid #e5e7eb;
            text-align: center;
        }

        .stat-card .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            color: #fff;
            margin-bottom: .5rem;
        }

        .stat-value {
            font-size: 1.6rem;
            font-weight: 800;
            color: #111827;
        }

        .stat-label {
            font-size: .75rem;
            color: #6b7280;
        }

        /* ── RESULTS TABLE ── */
        .result-card {
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, .05);
            border: 1px solid #e5e7eb;
            overflow: hidden;
        }

        .result-item {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: 1rem 1.2rem;
            border-bottom: 1px solid #f3f4f6;
            transition: background .2s;
        }

        .result-item:hover {
            background: #f9fafb;
        }

        .result-item:last-child {
            border: none;
        }

        .result-thumb {
            width: 56px;
            height: 56px;
            border-radius: 10px;
            object-fit: cover;
            flex-shrink: 0;
            background: #f3f4f6;
        }

        .result-info {
            flex: 1;
            min-width: 0;
        }

        .result-name {
            font-weight: 600;
            font-size: .88rem;
            color: #111827;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .result-meta {
            font-size: .75rem;
            color: #6b7280;
        }

        .saving-badge {
            font-weight: 700;
            font-size: .78rem;
            padding: 3px 10px;
            border-radius: 20px;
        }

        /* ── QUALITY SLIDER ── */
        .quality-slider {
            accent-color: var(--accent);
            width: 100%;
        }

        /* ── COMPARE ── */
        .compare-container {
            position: relative;
            border-radius: 12px;
            overflow: hidden;
            max-height: 400px;
        }

        .compare-container img {
            width: 100%;
            height: auto;
            display: block;
        }

        /* ── PROGRESS ── */
        .upload-progress {
            height: 6px;
            border-radius: 3px;
            overflow: hidden;
            background: #e5e7eb;
        }

        .upload-progress .bar {
            height: 100%;
            background: var(--brand-gradient);
            border-radius: 3px;
            transition: width .3s ease;
        }

        /* ── SYSTEM INFO ── */
        .sys-badge {
            font-size: .7rem;
            padding: 3px 8px;
            border-radius: 6px;
        }

        /* ── ANIMATIONS ── */
        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(15px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .slide-up {
            animation: slideUp .4s ease forwards;
        }

        /* ── RESPONSIVE ── */
        @media(max-width:768px) {
            .hero-section h1 {
                font-size: 1.6rem;
            }

            .dropzone {
                padding: 2rem 1rem;
            }
        }

        /* ── THEME TOGGLE ── */
        .theme-toggle-ic {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: #f8f9fa;
            color: #64748b;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: .95rem;
            transition: all .25s;
        }

        .theme-toggle-ic:hover {
            background: #e2e8f0;
            color: #334155;
        }

        /* ── DARK MODE ── */
        [data-bs-theme="dark"] body {
            background: #0f172a;
            color: #e2e8f0;
        }

        [data-bs-theme="dark"] .navbar {
            background: rgba(15, 23, 42, .95) !important;
            border-bottom: 1px solid rgba(255, 255, 255, .06);
        }

        [data-bs-theme="dark"] .brand-text {
            -webkit-text-fill-color: #34d399;
        }

        [data-bs-theme="dark"] .hero-section {
            background: linear-gradient(135deg, #064e3b, #0f172a);
        }

        [data-bs-theme="dark"] .text-gradient {
            -webkit-text-fill-color: #34d399;
        }

        [data-bs-theme="dark"] .stat-card {
            background: #1e293b;
            border-color: rgba(255, 255, 255, .06);
        }

        [data-bs-theme="dark"] .stat-value {
            color: #f1f5f9;
        }

        [data-bs-theme="dark"] .stat-label {
            color: #94a3b8;
        }

        [data-bs-theme="dark"] .card {
            background: #1e293b !important;
            border-color: rgba(255, 255, 255, .06) !important;
        }

        [data-bs-theme="dark"] .dropzone {
            background: #1e293b;
            border-color: #334155;
        }

        [data-bs-theme="dark"] .dropzone:hover,
        [data-bs-theme="dark"] .dropzone.dragover {
            border-color: var(--accent);
            background: #064e3b;
        }

        [data-bs-theme="dark"] .result-card {
            background: #1e293b;
            border-color: rgba(255, 255, 255, .06);
        }

        [data-bs-theme="dark"] .result-item {
            border-bottom-color: rgba(255, 255, 255, .04);
        }

        [data-bs-theme="dark"] .result-item:hover {
            background: rgba(255, 255, 255, .03);
        }

        [data-bs-theme="dark"] .result-name {
            color: #f1f5f9;
        }

        [data-bs-theme="dark"] .result-meta {
            color: #94a3b8;
        }

        [data-bs-theme="dark"] .bg-light {
            background: #0f172a !important;
        }

        [data-bs-theme="dark"] .upload-progress {
            background: #334155;
        }

        [data-bs-theme="dark"] .modal-content {
            background: #1e293b;
        }

        [data-bs-theme="dark"] footer {
            background: #0f172a !important;
            border-color: rgba(255, 255, 255, .06) !important;
        }

        [data-bs-theme="dark"] .bg-white {
            background-color: transparent !important;
        }

        [data-bs-theme="dark"] .shadow-sm {
            box-shadow: 0 1px 3px rgba(0, 0, 0, .3) !important;
        }

        [data-bs-theme="dark"] .text-muted {
            color: #94a3b8 !important;
        }

        [data-bs-theme="dark"] .theme-toggle-ic {
            background: rgba(255, 255, 255, .06);
            border-color: rgba(255, 255, 255, .1);
            color: #94a3b8;
        }

        [data-bs-theme="dark"] .theme-toggle-ic:hover {
            background: rgba(255, 255, 255, .12);
            color: #e2e8f0;
        }
    </style>
    <link rel="stylesheet" href="../shared/social.css">
</head>

<body>

    <!-- ═══════════ NAVBAR ═══════════ -->
    <nav class="navbar navbar-expand-lg sticky-top bg-white shadow-sm">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="#">
                <div class="brand-icon"><i class="bi bi-image"></i></div>
                <span class="brand-text">Image Converter</span>
            </a>
            <div class="d-flex align-items-center gap-2">
                <a href="https://www.php.net" target="_blank" class="sys-badge bg-primary bg-opacity-10 text-primary text-decoration-none" title="PHP">
                    <svg width="20" height="12" viewBox="0 0 120 60" class="me-1" style="vertical-align:middle">
                        <ellipse cx="60" cy="30" rx="60" ry="30" fill="#8892BF" /><text x="60" y="39" text-anchor="middle" fill="#fff" font-size="28" font-weight="bold" font-family="sans-serif">php</text>
                    </svg>PHP <?= $phpVersion ?>
                </a>
                <span class="sys-badge bg-success bg-opacity-10 text-success">
                    <i class="bi bi-check-circle-fill me-1"></i>GD <?= $webpSupport ? 'WebP OK' : 'No WebP' ?>
                </span>
                <button class="theme-toggle-ic" id="themeToggle" title="Cambia tema">
                    <i class="bi bi-sun-fill"></i>
                </button>
                <a href="https://github.com/jappalla/demo-image-converter" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary rounded-pill ms-1">
                    <i class="bi bi-github me-1"></i>GitHub
                </a>
                <a href="../" class="btn btn-sm btn-outline-secondary rounded-pill ms-1">
                    <i class="bi bi-arrow-left me-1"></i>Demo Hub
                </a>
            </div>
        </div>
    </nav>

    <!-- ═══════════ HERO ═══════════ -->
    <section class="hero-section">
        <div class="container">
            <div class="row align-items-center">
                <div class="col-lg-7">
                    <span class="badge bg-success bg-opacity-10 text-success fs-6 mb-2 px-3 py-2 rounded-pill">
                        <i class="bi bi-lightning-fill me-1"></i>Converti in un click
                    </span>
                    <h1 class="fw-800 mb-2">
                        Converti immagini in <span class="text-gradient">WebP</span>
                    </h1>
                    <p class="text-muted mb-3">
                        Riduci il peso delle immagini fino al 80% mantenendo la qualità. Upload multiplo,
                        regolazione qualità, anteprima istantanea e download in batch.
                    </p>
                    <div class="d-flex gap-3 flex-wrap small">
                        <span><i class="bi bi-filetype-jpg text-danger me-1"></i>JPG</span>
                        <span><i class="bi bi-filetype-png text-primary me-1"></i>PNG</span>
                        <span><i class="bi bi-filetype-gif text-warning me-1"></i>GIF</span>
                        <span><i class="bi bi-arrow-right mx-1"></i></span>
                        <span class="fw-bold text-success"><i class="bi bi-file-earmark-image me-1"></i>WebP</span>
                    </div>
                </div>
                <div class="col-lg-5 text-center d-none d-lg-block">
                    <i class="bi bi-file-earmark-arrow-down display-1 text-success opacity-25"></i>
                </div>
            </div>
        </div>
    </section>

    <!-- ═══════════ STATS ═══════════ -->
    <section class="container" style="margin-top:-1.5rem">
        <div class="row g-3" id="statsRow">
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#2563eb)"><i class="bi bi-images"></i></div>
                    <div class="stat-value" id="statTotal">0</div>
                    <div class="stat-label">Immagini Convertite</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#059669)"><i class="bi bi-arrow-down-circle"></i></div>
                    <div class="stat-value" id="statSaved">0 KB</div>
                    <div class="stat-label">Spazio Risparmiato</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:linear-gradient(135deg,#f59e0b,#d97706)"><i class="bi bi-speedometer2"></i></div>
                    <div class="stat-value" id="statAvgSave">0%</div>
                    <div class="stat-label">Riduzione Media</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#7c3aed)"><i class="bi bi-clock-history"></i></div>
                    <div class="stat-value" id="statAvgTime">0 ms</div>
                    <div class="stat-label">Tempo Medio</div>
                </div>
            </div>
        </div>
    </section>

    <!-- ═══════════ CONVERTER ═══════════ -->
    <section class="container py-4">
        <div class="row g-4">
            <!-- Left: Upload -->
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm rounded-4">
                    <div class="card-body p-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-cloud-upload me-2 text-success"></i>Upload Immagini</h5>

                        <!-- Quality control -->
                        <div class="mb-3">
                            <div class="d-flex justify-content-between small mb-1">
                                <span class="fw-bold">Qualità WebP</span>
                                <span id="qualityValue" class="text-success fw-bold">80%</span>
                            </div>
                            <input type="range" class="quality-slider" id="qualitySlider" min="1" max="100" value="80">
                            <div class="d-flex justify-content-between" style="font-size:.65rem;color:#9ca3af">
                                <span>Min (più leggero)</span>
                                <span>Max (più nitido)</span>
                            </div>
                        </div>

                        <!-- Dropzone -->
                        <div class="dropzone" id="dropzone">
                            <input type="file" multiple accept="image/jpeg,image/png,image/gif,image/bmp" id="fileInput">
                            <div class="dropzone-icon"><i class="bi bi-cloud-arrow-up"></i></div>
                            <h6 class="fw-bold mt-2 mb-1">Trascina qui le immagini</h6>
                            <p class="text-muted small mb-0">oppure clicca per selezionare</p>
                            <p class="text-muted small mb-0">JPG, PNG, GIF, BMP — Max 10MB ciascuno</p>
                        </div>

                        <!-- Progress -->
                        <div class="mt-3 d-none" id="progressWrap">
                            <div class="d-flex justify-content-between small mb-1">
                                <span id="progressText">Conversione in corso...</span>
                                <span id="progressPct">0%</span>
                            </div>
                            <div class="upload-progress">
                                <div class="bar" id="progressBar" style="width:0%"></div>
                            </div>
                        </div>

                        <!-- Actions -->
                        <div class="d-flex gap-2 mt-3">
                            <button class="btn btn-outline-danger btn-sm flex-grow-1" id="clearBtn" disabled>
                                <i class="bi bi-trash3 me-1"></i>Cancella Tutto
                            </button>
                        </div>

                        <!-- System Info -->
                        <div class="mt-3 p-3 bg-light rounded-3">
                            <h6 class="small fw-bold mb-2"><i class="bi bi-cpu me-1"></i>Info Sistema</h6>
                            <div class="row g-1 small text-muted">
                                <div class="col-6">PHP: <strong><?= PHP_VERSION ?></strong></div>
                                <div class="col-6">GD: <strong><?= $gdInfo['GD Version'] ?? 'N/A' ?></strong></div>
                                <div class="col-6">WebP: <strong class="<?= $webpSupport ? 'text-success' : 'text-danger' ?>"><?= $webpSupport ? 'Supportato' : 'Non supportato' ?></strong></div>
                                <div class="col-6">Max Upload: <strong><?= ini_get('upload_max_filesize') ?></strong></div>
                                <div class="col-6">OS: <strong><?= php_uname('s') ?></strong></div>
                                <div class="col-6">Server: <strong><?= $_SERVER['SERVER_SOFTWARE'] ?? 'N/A' ?></strong></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right: Results -->
            <div class="col-lg-7">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="fw-bold mb-0"><i class="bi bi-list-check me-2 text-success"></i>Risultati Conversione</h5>
                    <span class="badge bg-light text-dark" id="resultCount">0 file</span>
                </div>

                <!-- Empty state -->
                <div class="result-card" id="emptyState">
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-inbox display-4 opacity-25"></i>
                        <p class="mt-2 mb-0">Nessuna conversione effettuata</p>
                        <p class="small">Carica delle immagini per iniziare</p>
                    </div>
                </div>

                <!-- Results list -->
                <div class="result-card d-none" id="resultsList"></div>
            </div>
        </div>
    </section>

    <!-- ═══════════ FEATURES ═══════════ -->
    <section class="container pb-5">
        <div class="row g-3">
            <div class="col-md-3">
                <div class="stat-card">
                    <i class="bi bi-lightning-charge fs-3 text-warning"></i>
                    <h6 class="fw-bold mt-2 mb-1" style="font-size:.85rem">Conversione Rapida</h6>
                    <small class="text-muted">Elaborazione lato server con PHP GD</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <i class="bi bi-collection fs-3 text-primary"></i>
                    <h6 class="fw-bold mt-2 mb-1" style="font-size:.85rem">Batch Upload</h6>
                    <small class="text-muted">Converti più immagini contemporaneamente</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <i class="bi bi-sliders fs-3 text-success"></i>
                    <h6 class="fw-bold mt-2 mb-1" style="font-size:.85rem">Qualità Regolabile</h6>
                    <small class="text-muted">Da 1% a 100%, controllo completo</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <i class="bi bi-shield-lock fs-3 text-danger"></i>
                    <h6 class="fw-bold mt-2 mb-1" style="font-size:.85rem">Privacy</h6>
                    <small class="text-muted">Elaborazione locale, nessun cloud</small>
                </div>
            </div>
        </div>
    </section>

    <!-- ═══════════ FOOTER ═══════════ -->
    <footer class="bg-white border-top py-3 small text-muted">
        <div class="container">
            <div class="d-flex flex-wrap align-items-center justify-content-center gap-3 mb-2">
                <span class="fw-semibold" style="color:#6b7280">Built with:</span>
                <a href="https://www.php.net" target="_blank" class="text-decoration-none d-flex align-items-center gap-1" style="color:#8892BF" title="PHP">
                    <svg width="22" height="13" viewBox="0 0 120 60">
                        <ellipse cx="60" cy="30" rx="60" ry="30" fill="#8892BF" /><text x="60" y="39" text-anchor="middle" fill="#fff" font-size="28" font-weight="bold" font-family="sans-serif">php</text>
                    </svg>
                    PHP <?= PHP_VERSION ?>
                </a>
                <span class="text-muted">·</span>
                <a href="https://www.php.net/manual/en/book.image.php" target="_blank" class="text-decoration-none" style="color:#10b981" title="GD Library">GD Library</a>
                <span class="text-muted">·</span>
                <a href="https://getbootstrap.com" target="_blank" class="text-decoration-none" style="color:#7c3aed" title="Bootstrap">Bootstrap 5</a>
            </div>
            <div class="text-center">
                © 2026 <a href="../../" class="text-decoration-none">testscript.info</a> — Image Converter Enterprise Demo
                · <a href="../" class="text-decoration-none">Demo Hub</a>
            </div>
        </div>
    </footer>

    <!-- ═══════════ PREVIEW MODAL ═══════════ -->
    <div class="modal fade" id="previewModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header">
                    <h6 class="modal-title fw-bold" id="previewTitle">Anteprima</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-0">
                    <div class="row g-0">
                        <div class="col-6 bg-light p-3 text-center border-end">
                            <small class="text-muted d-block mb-2">Originale</small>
                            <img id="previewOrig" src="" class="img-fluid rounded" style="max-height:350px">
                        </div>
                        <div class="col-6 p-3 text-center" style="background:#ecfdf5">
                            <small class="text-success d-block mb-2">WebP</small>
                            <img id="previewWebp" src="" class="img-fluid rounded" style="max-height:350px">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════ TOAST ═══════════ -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index:1090">
        <div id="appToast" class="toast align-items-center border-0" role="alert">
            <div class="d-flex">
                <div class="toast-body" id="toastBody"></div>
                <button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast"></button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const dropzone = document.getElementById('dropzone');
            const fileInput = document.getElementById('fileInput');
            const qualSlider = document.getElementById('qualitySlider');
            const qualValue = document.getElementById('qualityValue');
            const progressW = document.getElementById('progressWrap');
            const progressBar = document.getElementById('progressBar');
            const progressTxt = document.getElementById('progressText');
            const progressPct = document.getElementById('progressPct');
            const emptyState = document.getElementById('emptyState');
            const resultsList = document.getElementById('resultsList');
            const resultCount = document.getElementById('resultCount');
            const clearBtn = document.getElementById('clearBtn');

            let allResults = [];

            // ── Quality slider ──
            qualSlider.addEventListener('input', () => {
                qualValue.textContent = qualSlider.value + '%';
            });

            // ── Drag & drop ──
            ['dragenter', 'dragover'].forEach(e => dropzone.addEventListener(e, ev => {
                ev.preventDefault();
                dropzone.classList.add('dragover');
            }));
            ['dragleave', 'drop'].forEach(e => dropzone.addEventListener(e, ev => {
                ev.preventDefault();
                dropzone.classList.remove('dragover');
            }));
            dropzone.addEventListener('drop', ev => handleFiles(ev.dataTransfer.files));
            fileInput.addEventListener('change', () => handleFiles(fileInput.files));

            // ── Upload & Convert ──
            function handleFiles(files) {
                if (!files.length) return;
                const formData = new FormData();
                for (const f of files) formData.append('images[]', f);
                formData.append('quality', qualSlider.value);

                progressW.classList.remove('d-none');
                progressBar.style.width = '0%';
                progressTxt.textContent = `Conversione di ${files.length} file...`;

                // Fake progress
                let pct = 0;
                const fakeInterval = setInterval(() => {
                    pct = Math.min(pct + Math.random() * 20, 90);
                    progressBar.style.width = pct + '%';
                    progressPct.textContent = Math.round(pct) + '%';
                }, 300);

                fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(r => r.json())
                    .then(data => {
                        clearInterval(fakeInterval);
                        progressBar.style.width = '100%';
                        progressPct.textContent = '100%';
                        progressTxt.textContent = 'Completato!';

                        setTimeout(() => progressW.classList.add('d-none'), 1500);

                        if (data.success && data.results) {
                            data.results.forEach(r => {
                                if (r.success) allResults.push(r);
                            });
                            renderResults();
                            updateStats(data.stats);
                            clearBtn.disabled = false;

                            // Toasts for errors
                            data.results.filter(r => !r.success).forEach(r => {
                                showToast(`❌ ${r.name}: ${r.error}`, 'text-bg-danger');
                            });
                            const okCount = data.results.filter(r => r.success).length;
                            if (okCount > 0) showToast(`✅ ${okCount} immagini convertite con successo!`, 'text-bg-success');
                        }
                    })
                    .catch(err => {
                        clearInterval(fakeInterval);
                        progressW.classList.add('d-none');
                        showToast('Errore di rete: ' + err.message, 'text-bg-danger');
                    });

                fileInput.value = '';
            }

            // ── Render Results ──
            function renderResults() {
                if (!allResults.length) {
                    emptyState.classList.remove('d-none');
                    resultsList.classList.add('d-none');
                    return;
                }
                emptyState.classList.add('d-none');
                resultsList.classList.remove('d-none');
                resultCount.textContent = allResults.length + ' file';

                resultsList.innerHTML = allResults.map((r, i) => `
                <div class="result-item slide-up" style="animation-delay:${i*60}ms">
                    <img src="${r.webp_url}" class="result-thumb" alt="${r.name}" loading="lazy">
                    <div class="result-info">
                        <div class="result-name">${r.name}</div>
                        <div class="result-meta">
                            ${r.width}×${r.height} · ${r.orig_size} → <strong class="text-success">${r.webp_size}</strong> · ${r.time_ms}ms · Q${r.quality}
                        </div>
                    </div>
                    <span class="saving-badge ${r.saved_pct > 30 ? 'bg-success bg-opacity-10 text-success' : 'bg-warning bg-opacity-10 text-warning'}">
                        -${r.saved_pct}%
                    </span>
                    <div class="d-flex gap-1">
                        <button class="btn btn-sm btn-outline-primary" onclick="previewImage('${r.orig_url}','${r.webp_url}','${r.name}')" title="Anteprima">
                            <i class="bi bi-eye"></i>
                        </button>
                        <a href="?download=${encodeURIComponent(r.webp_url.split('/').pop())}" class="btn btn-sm btn-outline-success" title="Download WebP">
                            <i class="bi bi-download"></i>
                        </a>
                    </div>
                </div>
            `).join('');
            }

            // ── Stats ──
            function updateStats(stats) {
                document.getElementById('statTotal').textContent = stats.total;
                document.getElementById('statSaved').textContent = stats.saved_bytes;

                if (allResults.length > 0) {
                    const avgSave = allResults.reduce((s, r) => s + r.saved_pct, 0) / allResults.length;
                    const avgTime = allResults.reduce((s, r) => s + r.time_ms, 0) / allResults.length;
                    document.getElementById('statAvgSave').textContent = avgSave.toFixed(1) + '%';
                    document.getElementById('statAvgTime').textContent = avgTime.toFixed(0) + ' ms';
                }
            }

            // ── Clear all ──
            clearBtn.addEventListener('click', () => {
                if (!confirm('Cancellare tutti i file convertiti?')) return;
                fetch(window.location.href, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: 'action=clear'
                }).then(() => {
                    allResults = [];
                    renderResults();
                    document.getElementById('statTotal').textContent = '0';
                    document.getElementById('statSaved').textContent = '0 KB';
                    document.getElementById('statAvgSave').textContent = '0%';
                    document.getElementById('statAvgTime').textContent = '0 ms';
                    clearBtn.disabled = true;
                    showToast('🗑️ Tutto cancellato', 'text-bg-secondary');
                });
            });

            // ── Toast ──
            function showToast(msg, cls = 'text-bg-success') {
                const t = document.getElementById('appToast');
                t.className = 'toast align-items-center border-0 ' + cls;
                document.getElementById('toastBody').innerHTML = msg;
                bootstrap.Toast.getOrCreateInstance(t, {
                    delay: 3000
                }).show();
            }
        });

        // ── Preview modal (global) ──
        function previewImage(origUrl, webpUrl, name) {
            document.getElementById('previewTitle').textContent = name;
            document.getElementById('previewOrig').src = origUrl;
            document.getElementById('previewWebp').src = webpUrl;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('previewModal')).show();
        }

        // ── Theme toggle ──
        (() => {
            const html = document.documentElement;
            const btn = document.getElementById('themeToggle');
            const saved = localStorage.getItem('demoConverter_theme');
            if (saved) html.setAttribute('data-bs-theme', saved);

            function updateIcon() {
                const isDark = html.getAttribute('data-bs-theme') === 'dark';
                btn.innerHTML = isDark ? '<i class="bi bi-sun-fill"></i>' : '<i class="bi bi-moon-stars-fill"></i>';
            }
            updateIcon();
            btn.addEventListener('click', () => {
                const next = html.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
                html.setAttribute('data-bs-theme', next);
                localStorage.setItem('demoConverter_theme', next);
                updateIcon();
            });
        })();
    </script>
    <script src="../shared/social.js"></script>

    <!-- Social Share Bar -->
    <div class="social-share">
        <a href="#" class="share-fb" title="Condividi su Facebook" onclick="shareOn('facebook')"><i class="bi bi-facebook"></i></a>
        <a href="#" class="share-x" title="Condividi su X" onclick="shareOn('x')"><i class="bi bi-twitter-x"></i></a>
        <a href="#" class="share-li" title="Condividi su LinkedIn" onclick="shareOn('linkedin')"><i class="bi bi-linkedin"></i></a>
        <a href="#" class="share-wa" title="Condividi su WhatsApp" onclick="shareOn('whatsapp')"><i class="bi bi-whatsapp"></i></a>
        <a href="#" class="share-tg" title="Condividi su Telegram" onclick="shareOn('telegram')"><i class="bi bi-telegram"></i></a>
    </div>
</body>

</html>