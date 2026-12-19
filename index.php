<?php
/**
 * mp3-dana - Minimalist Single-File Music Player
 * @license MIT
 * @author yusun000
 */

require_once('getid3/getid3.php');
$getID3 = new getID3;

// =========================================================================
//  ↓↓↓ CONFIGURATION / 基本設定 ↓↓↓
// =========================================================================
$allowedRoots = [
    'default' => 'music',      // Default music folder / デフォルトの音楽フォルダ
    'usb'     => 'music_usb'   // Additional folder (Optional) / 追加フォルダ（任意）
];
// =========================================================================
// Cover art options: existing cache is trusted by default for fast browsing.
$coverMaxSize = 1200;
$coverJpegQuality = 85;
$coverValidateCache = false;

$rootKey = $_GET['root'] ?? array_key_first($allowedRoots);
if (!array_key_exists($rootKey, $allowedRoots)) $rootKey = array_key_first($allowedRoots);
$musicRootName = $allowedRoots[$rootKey];
$baseDir = realpath(__DIR__ . DIRECTORY_SEPARATOR . $musicRootName);

if (!$baseDir) die("Error: Music directory not found.");

$requestedPathRel = $_GET['path'] ?? '';
$requestedPathRel = str_replace(['..', '\\'], '', $requestedPathRel);
$fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . $requestedPathRel);

if ($fullPath === false || strpos($fullPath, $baseDir) !== 0) {
    $fullPath = $baseDir; $requestedPathRel = '';
}

$hasQR = file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'qrcode.min.js');

// --- API: Lyrics & Info ---
if (isset($_GET['info'])) {
    $infoRelPath = $_GET['info'] ?? '';
    $cleanPath = preg_replace('/^' . preg_quote($musicRootName . '/', '/') . '/', '', $infoRelPath);
    $infoAbsPath = realpath($baseDir . DIRECTORY_SEPARATOR . $cleanPath);
    $lyrics = "";
    $lrc = "";

    if ($infoAbsPath && is_file($infoAbsPath)) {
        // Prefer a sidecar .lrc file with the same basename as the audio file.
        // Example: "01 - Song.mp3" -> "01 - Song.lrc"
        $lrcBase = pathinfo($infoAbsPath, PATHINFO_DIRNAME)
                 . DIRECTORY_SEPARATOR
                 . pathinfo($infoAbsPath, PATHINFO_FILENAME);

        foreach ([$lrcBase . '.lrc', $lrcBase . '.LRC'] as $lrcCandidate) {
            if (is_file($lrcCandidate) && is_readable($lrcCandidate)) {
                $lrc = file_get_contents($lrcCandidate);
                if ($lrc !== false) break;
                $lrc = "";
            }
        }

        // Fall back to embedded lyrics exposed by getID3.
        $fileInfo = $getID3->analyze($infoAbsPath);
        $lyrics = $fileInfo['comments']['lyrics'][0]
               ?? $fileInfo['id3v2']['comments']['unsynchronised_lyric'][0]
               ?? $fileInfo['tags']['quicktime']['lyrics'][0]
               ?? $fileInfo['tags']['vorbiscomment']['lyrics'][0]
               ?? $fileInfo['tags']['vorbiscomment']['unsyncedlyrics'][0]
               ?? "";
    }

    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'lyrics' => $lyrics,
        'lrc' => $lrc,
        'synced' => ($lrc !== "")
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$noCoverSvg = 'data:image/svg+xml;base64,'.base64_encode('<svg viewBox="0 0 200 200" xmlns="http://www.w3.org/2000/svg"><circle cx="100" cy="100" r="95" fill="#111" stroke="#333" stroke-width="2"/><circle cx="100" cy="100" r="15" fill="#222"/><path d="M95 110 L95 75 Q95 65 115 60 L115 90" stroke="#ff9900" stroke-width="5" fill="none" stroke-linecap="round"/><circle cx="85" cy="115" r="12" fill="#ff9900"/></svg>');

/** URL-encode each path component without encoding the / separators. */
function albumArtUrl($rootName, $dirRel, $fileName) {
    $rootParts = array_values(array_filter(
        explode('/', str_replace('\\', '/', trim($rootName, '/'))),
        static fn($part) => $part !== ''
    ));

    $dirParts = $dirRel === ''
        ? []
        : array_values(array_filter(
            explode('/', str_replace('\\', '/', trim($dirRel, '/'))),
            static fn($part) => $part !== ''
        ));

    $parts = array_merge($rootParts, $dirParts, [$fileName]);

    return implode('/', array_map('rawurlencode', $parts));
}

/** Locate an external JPEG; large ones are resized into cover_cache.jpg. */
function findCompatibleCover($dirAbs, $maxSize = 1200) {
    $names = [
        'Cover.jpg', 'cover.jpg', 'AlbumArtSmall.jpg', 'albumartsmall.jpg',
        'AlbumArt.jpg', 'albumart.jpg', 'Album.jpg', 'album.jpg',
        'Folder.jpg', 'folder.jpg', 'Thumb.jpg', 'thumb.jpg'
    ];
    foreach ($names as $name) {
        $path = $dirAbs . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || !is_readable($path)) continue;
        $info = @getimagesize($path);
        if ($info !== false && $info[2] === IMAGETYPE_JPEG &&
            $info[0] > 0 && $info[1] > 0) {
            return ['name' => $name, 'width' => $info[0], 'height' => $info[1]];
        }
    }
    return null;
}

/** Validate old JPEG cache when explicitly requested. */
function isValidCoverCache($path, $maxSize) {
    if (!is_file($path) || !is_readable($path)) return false;
    $info = @getimagesize($path);
    return $info !== false && $info[2] === IMAGETYPE_JPEG &&
           $info[0] > 0 && $info[1] > 0 &&
           $info[0] <= $maxSize && $info[1] <= $maxSize;
}

/** Decode embedded artwork and write a real RGB JPEG, max size on either axis. */
function saveAlbumCoverJpeg($imageData, $cacheAbs, $maxSize, $quality) {
    if (!is_string($imageData) || $imageData === '' ||
        !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return false;
    $src = @imagecreatefromstring($imageData);
    if ($src === false) return false;
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w <= 0 || $h <= 0) { imagedestroy($src); return false; }
    $scale = min(1.0, $maxSize / max($w, $h));
    $dw = max(1, (int) round($w * $scale));
    $dh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($dw, $dh);
    if ($dst === false) { imagedestroy($src); return false; }
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $dw - 1, $dh - 1, $white);
    $ok = imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $w, $h);
    imagedestroy($src);
    if (!$ok) { imagedestroy($dst); return false; }
    // Write in the same directory; don't leave a partially written JPEG behind.
    $temp = @tempnam(dirname($cacheAbs), '.cover-');
    if ($temp === false) { imagedestroy($dst); return false; }
    $ok = @imagejpeg($dst, $temp, $quality);
    imagedestroy($dst);

    if ($ok) {
      // MiniDLNAなど他ユーザーから読み取れるようにする
      $ok = @chmod($temp, 0644);
    }

    if ($ok) {
      $ok = @rename($temp, $cacheAbs);
    }

    if (!$ok) @unlink($temp);
    return $ok;
}

/** Track the source of a generated external-art cache across requests. */
function externalCoverSignature($path) {
    $stat = @stat($path);
    return $stat === false ? null : [$stat['mtime'], $stat['size']];
}

function saveExternalCoverRecord($path, $name, $signature) {
    $json = json_encode(['version' => 1, 'source' => $name, 'signature' => $signature],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) return false;
    $temp = @tempnam(dirname($path), '.cover-source-');
    if ($temp === false) return false;
    if (@file_put_contents($temp, $json) !== false && @chmod($temp, 0644) &&
        @rename($temp, $path)) return true;
    @unlink($temp);
    return false;
}

function isSupportedAudioFile($filename) {
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return in_array($extension, ['mp3', 'm4a', 'w4a', 'flac', 'wav'], true);
}

/**
 * List media without interpreting directory names as glob patterns.
 * Case-insensitive extensions, deterministic ordering.
 */
function listMediaFiles($dirAbs) {
    $files = [];
    foreach (scandir($dirAbs) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $dirAbs . DIRECTORY_SEPARATOR . $name;
        if (is_file($path) && isSupportedAudioFile($name)) {
            $files[] = $path;
        }
    }
    sort($files, SORT_STRING);
    return $files;
}

/**
 * Build a lightweight fingerprint of media files without reading their tags.
 * Include every file in immediate subdirectories so a new first track invalidates
 * the parent's negative cover cache, too.
 */
function coverScanSnapshot($dirAbs) {
    $files = listMediaFiles($dirAbs);
    foreach (scandir($dirAbs) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $sub = $dirAbs . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($sub)) continue;
        $subFiles = listMediaFiles($sub);
        if ($subFiles) $files[] = $subFiles[0];
        // Remember the other tracks as well: a newly added/removed track changes the snapshot.
        foreach (array_slice($subFiles, 1) as $extra) $files[] = $extra;
    }

    $snapshot = [];
    $prefixLength = strlen($dirAbs) + 1;
    foreach ($files as $file) {
        $stat = @stat($file);
        if ($stat === false) return null; // Do not cache an incomplete scan.
        $snapshot[substr($file, $prefixLength)] = [$stat['mtime'], $stat['size']];
    }
    ksort($snapshot, SORT_STRING);
    return $snapshot;
}

/** Persist a negative result atomically; a failed write must not break playback. */
function saveNoCoverSnapshot($path, $snapshot) {
    $json = json_encode(['version' => 1, 'result' => 'not_found', 'files' => $snapshot],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) return;
    $temp = @tempnam(dirname($path), '.cover-check-');
    if ($temp === false) return;
    if (@file_put_contents($temp, $json) !== false && @chmod($temp, 0644) && @rename($temp, $path)) return;
    @unlink($temp);
}

function getAlbumCover($dirAbs, $dirRel, $musicRootName, $defaultSvg) {
    global $getID3, $coverMaxSize, $coverJpegQuality, $coverValidateCache;
    $cacheName = 'cover_cache.jpg';
    $cacheAbs = $dirAbs . DIRECTORY_SEPARATOR . $cacheName;
    $cacheUrl = albumArtUrl($musicRootName, $dirRel, $cacheName);

    $sourceRecordPath = $dirAbs . DIRECTORY_SEPARATOR . '.cover_source.json';
    $sourceRecord = is_file($sourceRecordPath)
        ? json_decode(@file_get_contents($sourceRecordPath), true) : null;
    // Check external artwork before accepting an old embedded-art or negative cache.
    $external = findCompatibleCover($dirAbs, $coverMaxSize);
    if ($external !== null) {
        $sourcePath = $dirAbs . DIRECTORY_SEPARATOR . $external['name'];
        $sourceUrl = albumArtUrl($musicRootName, $dirRel, $external['name']);
        // Small external JPEGs can be served directly without creating a cache.
        if ($external['width'] <= $coverMaxSize && $external['height'] <= $coverMaxSize) {
            return $sourceUrl;
        }
        $signature = externalCoverSignature($sourcePath);
        $sameSource = is_array($sourceRecord) &&
            ($sourceRecord['version'] ?? null) === 1 &&
            ($sourceRecord['source'] ?? null) === $external['name'] &&
            ($sourceRecord['signature'] ?? null) === $signature;
        if ($signature !== null && $sameSource && is_file($cacheAbs) &&
            (!$coverValidateCache || isValidCoverCache($cacheAbs, $coverMaxSize))) {
            return $cacheUrl;
        }

        if (is_writable($dirAbs)) {
            // Reuse the same RGB conversion / resize as embedded artwork.
            $image = @file_get_contents($sourcePath);
            if ($image !== false &&
                saveAlbumCoverJpeg($image, $cacheAbs, $coverMaxSize, $coverJpegQuality)) {
                // Never keep an outdated provenance record if updating it fails.
                @unlink($sourceRecordPath);
                if ($signature !== null &&
                    saveExternalCoverRecord($sourceRecordPath, $external['name'], $signature)) {
                    @unlink($dirAbs . DIRECTORY_SEPARATOR . '.cover_checked.json');
                    return $cacheUrl;
                }
                // Without provenance a future request could mistake this for embedded art.
                @unlink($cacheAbs);
                return $sourceUrl;
            }
        }
        // Even without GD or write access, the original JPEG remains viewable.
        return $sourceUrl;
    }

    // A removed source must not leave its derived cache masquerading as embedded art.
    if (is_array($sourceRecord) && ($sourceRecord['version'] ?? null) === 1) {
        @unlink($cacheAbs);
        @unlink($sourceRecordPath);
        // If cleanup failed, ignore the stale generated image for this request.
    } elseif (is_file($cacheAbs) && !$coverValidateCache) {
        return $cacheUrl; // Original embedded-art fast path.
    }
    if (!is_array($sourceRecord) && isValidCoverCache($cacheAbs, $coverMaxSize)) return $cacheUrl;

    if (!is_writable($dirAbs)) return $defaultSvg;

    $negativeCache = $dirAbs . DIRECTORY_SEPARATOR . '.cover_checked.json';
    $snapshot = coverScanSnapshot($dirAbs);
    if ($snapshot === null) return $defaultSvg;
    $previous = is_file($negativeCache) ? json_decode(@file_get_contents($negativeCache), true) : null;
    if (is_array($previous) && ($previous['version'] ?? null) === 1 &&
        ($previous['result'] ?? null) === 'not_found' &&
        isset($previous['files']) && $previous['files'] === $snapshot) {
        return $defaultSvg; // Metadata unchanged; skip getID3 entirely.
    }

    // Keep the prior selection rule: all direct tracks and the first in each subdirectory.
    $files = listMediaFiles($dirAbs);
    foreach (scandir($dirAbs) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $sub = $dirAbs . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($sub)) continue;
        $subFiles = listMediaFiles($sub);
        if ($subFiles) $files[] = $subFiles[0];
    }
    $scanComplete = true;
    foreach ($files as $f) {
        $info = $getID3->analyze($f);
        if (!is_array($info) || !empty($info['error'])) {
            $scanComplete = false;
            continue;
        }
        foreach ($info['comments']['picture'] ?? [] as $picture) {
            $data = $picture['data'] ?? null;
            if ($data !== null) {
                if (saveAlbumCoverJpeg($data, $cacheAbs, $coverMaxSize, $coverJpegQuality)) {
                    @unlink($negativeCache);
                    return $cacheUrl;
                }
                return $defaultSvg; // Do not cache a failed image conversion.
            }
        }
    }
    if ($scanComplete) saveNoCoverSnapshot($negativeCache, $snapshot);
    return $defaultSvg;
}

function renderBreadcrumbs($path, $rootKey) {
    $parts = array_filter(explode('/', $path));
    $html = '<a href="?root='.urlencode($rootKey).'&path=" style="color:var(--accent); text-decoration:none;">🏠</a>';
    $acc = '';
    foreach ($parts as $part) {
        $acc .= ($acc ? '/' : '') . $part;
        $html .= '<span style="opacity:0.3; margin: 0 8px;">/</span>';
        $html .= '<a href="?root='.urlencode($rootKey).'&path='.urlencode($acc).'" style="color:inherit; text-decoration:none;">'.htmlspecialchars($part).'</a>';
    }
    return $html;
}

$items = scandir($fullPath);
$directories = []; $songs = [];
if ($items !== false) {
    foreach ($items as $item) {
        if ($item[0] === '.') continue;
        $abs = $fullPath . DIRECTORY_SEPARATOR . $item;
        $rel = trim($requestedPathRel . '/' . $item, '/');
        if (is_dir($abs)) {
            $directories[] = ['name' => $item, 'path' => $rel, 'cover' => getAlbumCover($abs, $rel, $musicRootName, $noCoverSvg)];
        } elseif (is_file($abs) && isSupportedAudioFile($item)) {
            $songs[] = ['name' => $item, 'path' => $rel];
        }
    }
}
sort($songs);
$currentCover = getAlbumCover($fullPath, $requestedPathRel, $musicRootName, $noCoverSvg);
$hasSongs = (count($songs) > 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0d0d0d">
    <title><?php echo htmlspecialchars($requestedPathRel ?: 'Home'); ?> // mp3-dana</title>
    <?php if ($hasQR): ?><script src="qrcode.min.js"></script><?php endif; ?>
    <style>
        :root { background-color: var(--bg); --bg: #0d0d0d; --card: #181818; --accent: #ff9900; --text: #eee; --panel: #1a1a1a; --border: #333; }
        :root.light { --bg: #f5f5f5; --card: #ffffff; --accent: #e67e22; --text: #333; --panel: #eaeaea; --border: #ccc; }
        body { font-family: sans-serif; background: var(--bg); color: var(--text); margin: 0; padding-bottom: 190px; transition: 0.3s; }
        .container { max-width: 1100px; margin: 0 auto; padding: 20px; }
        .root-nav { display: flex; gap: 10px; margin-bottom: 20px; }
        .root-nav a { text-decoration: none; color: #888; background: var(--panel); padding: 8px 18px; border-radius: 20px; font-size: 0.8rem; border: 1px solid var(--border); }
        .root-nav a.active { background: var(--accent); color: #fff; border-color: var(--accent); font-weight: bold; }
        .toolbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; background: var(--panel); padding: 12px 20px; border-radius: 8px; border: 1px solid var(--border); }
        .theme-btn, .view-btn { background: #333; color: #fff; border: none; padding: 0 12px; height: 32px; line-height: 32px; border-radius: 4px; cursor: pointer; font-size: 0.75rem; margin-left: 5px; vertical-align: middle; display: inline-flex; align-items: center; gap: 5px; }
        .view-btn.active { background: var(--accent); }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 25px; }
        .card { background: var(--card); padding: 15px; border-radius: 10px; text-decoration: none; color: inherit; transition: 0.2s; border: 1px solid var(--border); }
        .card:hover { transform: translateY(-5px); box-shadow: 0 5px 15px rgba(0,0,0,0.3); }
        .card img { width: 100%; aspect-ratio: 1/1; object-fit: cover; margin-bottom: 12px; border-radius: 4px; }
        .view-circle .card img { border-radius: 50%; }
        .view-list .grid { grid-template-columns: 1fr; }
        .view-list .card { display: flex; align-items: center; gap: 20px; padding: 10px; }
        .view-list .card img { width: 60px; margin-bottom: 0; }
        .song-item { padding-right: 20px; border-bottom: 1px solid rgba(128,128,128,0.2); display: flex; align-items: center; }
        .song-item:hover { background: rgba(128,128,128,0.1); }
        .song-item.playing { color: var(--accent); font-weight: bold; border-left: 4px solid var(--accent); }
        .song-play { display: flex; align-items: center; flex: 1; min-width: 0; min-height: 44px; padding: 12px 20px; background: transparent; border: 0; color: inherit; font: inherit; text-align: left; cursor: pointer; }
        .song-play .s-name { min-width: 0; overflow-wrap: break-word; }
        .song-next { flex: 0 0 auto; width: 46px; min-height: 36px; padding: 2px 4px; font: .72rem sans-serif; background: transparent; border: 0; color: var(--text); opacity: .65; cursor: pointer; }
        .song-next:disabled { opacity: .35; cursor: default; }
        .song-next:enabled:hover, .song-next:focus { opacity: 1; }
        .song-next[aria-pressed="true"] { color: var(--accent); opacity: 1; }
        #player-bar { position: fixed; bottom: 0; width: 100%; background: var(--panel); border-top: 1px solid var(--border); backdrop-filter: blur(15px); padding: 20px 0; z-index: 1150; }
        #player-bar[hidden] { display: none; }
        #queued-song { max-width: 100%; margin-top: 6px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        #folder-status:empty { display: none; }
        .player-inner { max-width: 1200px; margin: 0 auto; display: flex; align-items: center; gap: 25px; padding: 0 20px; }
        #cover-art-mini { width: 64px; height: 64px; border-radius: 4px; object-fit: cover; border: 1px solid var(--border); transition: 0.3s; cursor: pointer; flex-shrink: 0; }
        /* The expanded cover is a responsive layer, not a resized player thumbnail. */
        #cover-expanded { display: none; position: fixed; top: 0; right: 0; bottom: 0; left: 0; z-index: 1200; background: rgba(0,0,0,.82); backdrop-filter: blur(12px); padding: 18px 18px 150px; box-sizing: border-box; align-items: center; justify-content: center; }
        #cover-expanded.open { display: flex; }
        .cover-open #player-bar { z-index: 1300; }
        .cover-panel { position: relative; display: flex; flex-direction: column; align-items: center; gap: 12px; width: min(560px, 100%); max-height: 100%; min-height: 0; padding: 14px; box-sizing: border-box; background: var(--panel); border: 1px solid var(--border); border-radius: 12px; box-shadow: 0 14px 50px rgba(0,0,0,.5); }
        #cover-art-large { display: block; width: 100%; height: auto; max-height: min(60vh, 510px); min-height: 0; object-fit: contain; border-radius: 6px; }
        #cover-expanded-title { max-width: 100%; font-size: .85rem; font-weight: bold; text-align: center; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        #cover-spectrum { width: 100%; height: 76px; display: block; border-radius: 5px; background: rgba(128,128,128,.08); }
        #cover-spectrum[hidden] { display: none; }
        #cover-close { position: absolute; top: 8px; right: 8px; width: 32px; height: 32px; cursor: pointer; color: #fff; background: rgba(0,0,0,.75); border: 1px solid #777; border-radius: 50%; font-size: 1.25rem; }
        @media (max-height: 600px) { #cover-expanded { padding-bottom: 120px; } #cover-art-large { max-height: 42vh; } #cover-spectrum { height: 50px; } }
        @media (max-width: 640px) { #cover-expanded { padding: 12px 12px 165px; } .cover-panel { padding: 10px; } #cover-art-large { max-height: 48vh; } #cover-spectrum { height: 55px; } }
        .player-info { flex: 1; min-width: 0; }
        .track-heading { display: flex; align-items: center; margin-bottom: 8px; }
        .ctrl-btn.player-shortcut { flex: 0 0 auto; margin-left: 6px; padding: 4px 7px; text-decoration: none; }
        #fullscreen-status { margin-bottom: 8px; font-size: .75rem; }
        #fullscreen-status:empty { display: none; }
        #play-title { flex: 1; min-width: 0; font-size: 0.9rem; font-weight: bold; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        audio { width: 100%; height: 35px; filter: invert(0.9) hue-rotate(180deg); }
        .btn-group { display: flex; gap: 10px; margin-top: 10px; align-items: center; }
        .ctrl-btn { background: #333; border: 1px solid #444; color: #fff; padding: 4px 14px; border-radius: 15px; cursor: pointer; font-size: 0.7rem; }
        .ctrl-btn.active { background: var(--accent); }
        #qr-box { display: none; position: absolute; bottom: 100px; left: 20px; background: white; padding: 12px; border-radius: 8px;  box-shadow: 0 0 20px rgba(0,0,0,0.5); z-index: 1200; }
        #qr-box img { border-radius: 0 !important; }
        #lyrics-box { position: fixed; bottom: 140px; right: 20px; width: min(420px, calc(100vw - 40px)); max-height: 58vh; background: rgba(0,0,0,0.92); border-radius: 12px; border: 1px solid #444; color: #fff; z-index: 1100; overflow: hidden; box-shadow: 0 10px 35px rgba(0,0,0,0.35); }
        #lyrics-box[hidden] { display: none; }
        #lyrics-toolbar { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-bottom: 1px solid #333; background: rgba(255,255,255,0.04); position: relative; z-index: 4; flex-shrink: 0; }
        #lyrics-status { flex: 1; font-size: 0.72rem; color: #aaa; letter-spacing: 0.04em; }
        .lyrics-btn { background: #333; border: 1px solid #555; color: #fff; padding: 4px 10px; border-radius: 14px; cursor: pointer; font-size: 0.68rem; }
        .lyrics-btn.active { background: var(--accent); border-color: var(--accent); }
        #lyrics-content { max-height: calc(58vh - 46px); overflow-y: auto; padding: 24vh 20px; box-sizing: border-box; }
        .lyric-line { margin: 0; padding: 7px 8px; border-radius: 7px; line-height: 1.65; opacity: 0.36; font-size: 0.92rem; transition: opacity 0.22s, transform 0.22s, font-size 0.22s, background 0.22s; cursor: pointer; white-space: pre-wrap; }
        .lyric-line:hover { opacity: 0.8; background: rgba(255,255,255,0.06); }
        .lyric-line.past { opacity: 0.52; }
        .lyric-line.current { opacity: 1; background: rgba(255,153,0,0.14); font-size: 1.08rem; font-weight: bold; transform: scale(1.015); }
        #lyrics-box.focus-mode .lyric-line { display: none; }
        #lyrics-box.focus-mode .lyric-line.current,
        #lyrics-box.focus-mode .lyric-line.current + .lyric-line { display: block; }
        #lyrics-box.focus-mode #lyrics-content { padding-top: 22vh; padding-bottom: 22vh; }
        .plain-lyrics { white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.8; font-size: 0.88rem; padding: 20px; }
        #lyrics-content.plain-mode { padding: 0; }
        #lyrics-return { display: none; position: absolute; right: 14px; bottom: 14px; z-index: 3; background: var(--accent); color: #fff; border: 0; border-radius: 18px; padding: 7px 12px; cursor: pointer; font-size: 0.7rem; box-shadow: 0 3px 12px rgba(0,0,0,0.35); }
        @media (max-width: 640px) {
            #lyrics-box { left: 10px; right: 10px; bottom: 135px; width: auto; max-height: 55vh; }
            #lyrics-content { max-height: calc(55vh - 46px); }
        }
    </style>
</head>
<body class="view-square">

<p id="folder-status" class="container" role="status"></p>
<div id="folder-view" class="container"
     data-root="<?php echo htmlspecialchars($rootKey); ?>"
     data-path="<?php echo htmlspecialchars($requestedPathRel); ?>"
     data-cover="<?php echo htmlspecialchars($currentCover); ?>">
    <div class="root-nav">
        <?php foreach ($allowedRoots as $key => $name): ?>
            <a href="?root=<?php echo urlencode($key); ?>" class="<?php echo $rootKey === $key ? 'active' : ''; ?>"><?php echo htmlspecialchars(strtoupper($key)); ?></a>
        <?php endforeach; ?>
    </div>

    <div class="toolbar">
        <div style="font-size: 0.9rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?php echo renderBreadcrumbs($requestedPathRel, $rootKey); ?></div>
        <div style="flex-shrink: 0; display: flex;">
            <button class="theme-btn" onclick="toggleTheme()"><span>🌓</span> Theme</button>
            <button class="view-btn" id="btn-circle" onclick="setView('view-circle')">Circle</button>
            <button class="view-btn" id="btn-square" onclick="setView('view-square')">Square</button>
            <button class="view-btn" id="btn-list" onclick="setView('view-list')">List</button>
        </div>
    </div>

    <div class="grid">
        <?php foreach ($directories as $dir): ?>
            <a class="card" href="?root=<?php echo urlencode($rootKey); ?>&path=<?php echo urlencode($dir['path']); ?>">
                <img src="<?php echo htmlspecialchars($dir['cover']); ?>" loading="lazy">
                <div><?php echo htmlspecialchars($dir['name']); ?></div>
            </a>
        <?php endforeach; ?>
    </div>

    <div style="margin-top: 40px;">
        <?php foreach ($songs as $index => $song): ?>
            <div class="song-item song" data-index="<?php echo $index; ?>" data-src="<?php echo htmlspecialchars($musicRootName . '/' . $song['path']); ?>">
                <button type="button" class="song-play">
                    <span style="flex: 0 0 35px; opacity: 0.3; font-size: 0.8rem;"><?php echo str_pad($index+1, 2, '0', STR_PAD_LEFT); ?></span>
                    <span class="s-name"><?php echo htmlspecialchars($song['name']); ?></span>
                </button>
                <button type="button" class="song-next" aria-pressed="false" aria-label="Play next: <?php echo htmlspecialchars($song['name']); ?>" disabled>NEXT</button>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div id="lyrics-box" hidden>
    <div id="lyrics-toolbar">
        <span id="lyrics-status">LYRICS</span>
        <button id="lyrics-follow-btn" class="lyrics-btn active" onclick="resumeLyricsFollow()">FOLLOW</button>
        <button id="lyrics-focus-btn" class="lyrics-btn" onclick="toggleLyricsFocus()">FOCUS</button>
        <button type="button" class="lyrics-btn" onclick="toggleLyricsPanel(true)" aria-label="Hide lyrics" title="Hide lyrics">×</button>
    </div>
    <div id="lyrics-content"></div>
    <button id="lyrics-return" onclick="resumeLyricsFollow()">Return to current line</button>
</div>

<div id="cover-expanded" role="dialog" aria-label="Expanded album cover" aria-modal="true" onclick="if(event.target === this) toggleCoverZoom(false)">
    <div class="cover-panel">
        <button type="button" id="cover-close" aria-label="Close expanded cover" onclick="toggleCoverZoom(false)">×</button>
        <img id="cover-art-large" src="<?php echo htmlspecialchars($currentCover); ?>" alt="Album cover">
        <div id="cover-expanded-title">Ready to play</div>
        <canvas id="cover-spectrum" aria-label="Audio frequency visualizer"></canvas>
    </div>
</div>

<div id="player-bar"<?php if (!$hasSongs) echo ' hidden'; ?>>
    <?php if ($hasQR): ?><div id="qr-box"><div id="qrcode"></div></div><?php endif; ?>
    <div class="player-inner">
        <img id="cover-art-mini" src="<?php echo htmlspecialchars($currentCover); ?>" onclick="toggleCoverZoom()" title="Click to zoom" alt="Album cover" role="button" tabindex="0" onkeydown="if(event.key === 'Enter' || event.key === ' ') { event.preventDefault(); toggleCoverZoom(); }">
        <div class="player-info">
            <div class="track-heading">
                <div id="play-title" aria-live="polite">Ready to play</div>
                <button type="button" id="lyrics-toggle" class="ctrl-btn player-shortcut" onclick="toggleLyricsPanel()" aria-controls="lyrics-box" aria-expanded="false" hidden>LYRICS</button>
                <a id="playing-folder" class="ctrl-btn player-shortcut" aria-label="Open the currently playing album" title="Open the currently playing album" hidden>ALBUM</a>
                <button type="button" id="fullscreen-btn" class="ctrl-btn player-shortcut" onclick="toggleFullscreen()" aria-label="Enter fullscreen" title="Enter fullscreen" hidden>FULL</button>
            </div>
            <div id="fullscreen-status" role="status"></div>
            <audio id="audio-main" controls autoplay></audio>
            <button type="button" id="queued-song" class="ctrl-btn" onclick="clearNextSong()" hidden></button>
            <div class="btn-group">
                <button id="shuf-btn" class="ctrl-btn" onclick="toggleShuffle()">SHUFFLE</button>
                <button id="rep-btn" class="ctrl-btn active" onclick="toggleRepeat()">ALL REPEAT</button>
                <button id="vis-btn" class="ctrl-btn active" onclick="toggleVisualizer()" aria-pressed="true" title="Toggle cover visualizer">VIS</button>
                <?php if ($hasQR): ?><button class="ctrl-btn" onclick="toggleQR()">QR</button><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
    const audio = document.getElementById('audio-main'),
          playerBar = document.getElementById('player-bar'),
          playingFolder = document.getElementById('playing-folder'),
          lyricsToggle = document.getElementById('lyrics-toggle'),
          fullscreenButton = document.getElementById('fullscreen-btn'),
          fullscreenStatus = document.getElementById('fullscreen-status'),
          queuedButton = document.getElementById('queued-song'),
          folderStatus = document.getElementById('folder-status'),
          lyricsBox = document.getElementById('lyrics-box'),
          lyricsContent = document.getElementById('lyrics-content'),
          lyricsStatus = document.getElementById('lyrics-status'),
          lyricsFollowBtn = document.getElementById('lyrics-follow-btn'),
          lyricsFocusBtn = document.getElementById('lyrics-focus-btn'),
          lyricsReturnBtn = document.getElementById('lyrics-return'),
          miniCover = document.getElementById('cover-art-mini'),
          expandedCover = document.getElementById('cover-expanded'),
          largeCover = document.getElementById('cover-art-large'),
          expandedTitle = document.getElementById('cover-expanded-title'),
          spectrumCanvas = document.getElementById('cover-spectrum'),
          visualizerButton = document.getElementById('vis-btn');

    let isShuffle = false, repeatMode = 1, currentIndex = -1, qrcode = null;
    let folderView = document.getElementById('folder-view');
    let visibleAlbum = readAlbum(folderView), playingAlbum = null, nextSong = null;
    let nextAvailable = false, lyricsRequest = 0, folderRequest = 0;
    let visibleUrl = window.location.href;

    function readAlbum(view) {
        const root = view.dataset.root;
        return {
            key: JSON.stringify([root, view.dataset.path]),
            root,
            url: '?root=' + encodeURIComponent(root) + '&path=' + encodeURIComponent(view.dataset.path),
            cover: view.dataset.cover,
            tracks: Array.from(view.querySelectorAll('.song'), row => ({
                src: row.dataset.src,
                name: row.querySelector('.s-name').textContent
            }))
        };
    }

    async function browseFolder(url, fromHistory) {
        const request = ++folderRequest;
        folderStatus.textContent = '';
        try {
            const response = await fetch(url, {credentials: 'same-origin'});
            if (!response.ok) throw new Error('Folder request failed');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const parsedView = page.getElementById('folder-view');
            if (!parsedView) throw new Error('Folder view missing');
            if (request !== folderRequest) return;

            if (!fromHistory) history.pushState(null, '', url);
            visibleUrl = window.location.href;
            const view = document.importNode(parsedView, true);
            folderView.parentNode.replaceChild(view, folderView);
            folderView = view;
            visibleAlbum = readAlbum(view);
            setView(localStorage.getItem('music_view_mode') || 'view-square');
            updateSongList();
            if (!playingAlbum) {
                playerBar.hidden = visibleAlbum.tracks.length === 0;
                miniCover.src = largeCover.src = visibleAlbum.cover;
                document.title = page.title;
            }
            const qrBox = document.getElementById('qr-box');
            if (qrBox) qrBox.style.display = 'none';
            if (!fromHistory) window.scrollTo(0, 0);
        } catch (error) {
            if (request !== folderRequest) return;
            if (fromHistory) history.replaceState(null, '', visibleUrl);
            folderStatus.textContent = 'Could not open this folder. Please try again.';
        }
    }

    document.addEventListener('click', event => {
        const inFolder = folderView.contains(event.target);
        const button = event.target.closest('.song-play, .song-next');
        if (inFolder && button && !button.disabled) {
            const index = Number(button.closest('.song').dataset.index);
            if (button.classList.contains('song-next')) toggleNextSong(index);
            else playSong(index);
            return;
        }
        const link = event.target.closest('a');
        if (!link || (!inFolder && link !== playingFolder) || event.defaultPrevented ||
            event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        browseFolder(link.href, false);
    });
    window.addEventListener('popstate', () => browseFolder(window.location.href, true));
    let syncedLyrics = [], currentLyricIndex = -1, lyricsFollow = true, lyricsFocus = false;
    let lyricsProgrammaticScroll = false;
    let lyricsVisible = localStorage.getItem('music_lyrics') !== 'off';

    function setView(mode) {
        document.body.classList.remove('view-circle','view-square','view-list');
        document.body.classList.add(mode);
        localStorage.setItem('music_view_mode', mode);
        document.querySelectorAll('.view-btn').forEach(b => b.classList.toggle('active', b.getAttribute('onclick').includes(mode)));
    }

    function applyTheme(isLight) {
        const root = document.documentElement;
        root.classList.toggle('light', isLight);
        const background = getComputedStyle(root).getPropertyValue('--bg').trim();
        document.querySelector('meta[name="theme-color"]').setAttribute('content', background);
    }

    function toggleTheme() {
        const isLight = !document.documentElement.classList.contains('light');
        applyTheme(isLight);
        localStorage.setItem('music_theme', isLight ? 'light' : 'dark');
    }

    const fullscreenRoot = document.documentElement;
    const requestPageFullscreen =
        (document.fullscreenEnabled !== false && fullscreenRoot.requestFullscreen) ||
        (document.webkitFullscreenEnabled !== false && fullscreenRoot.webkitRequestFullscreen);
    fullscreenButton.hidden = !requestPageFullscreen;

    function isPageFullscreen() {
        return Boolean(document.fullscreenElement || document.webkitFullscreenElement);
    }

    function updateFullscreenButton() {
        const active = isPageFullscreen();
        fullscreenButton.textContent = active ? 'EXIT' : 'FULL';
        fullscreenButton.title = active ? 'Exit fullscreen' : 'Enter fullscreen';
        fullscreenButton.setAttribute('aria-label', fullscreenButton.title);
        fullscreenStatus.textContent = '';
    }

    function showFullscreenError() {
        fullscreenStatus.textContent = 'Could not change fullscreen mode.';
    }

    async function toggleFullscreen() {
        fullscreenStatus.textContent = '';
        try {
            if (document.fullscreenElement) await document.exitFullscreen();
            else if (document.webkitFullscreenElement) await document.webkitExitFullscreen();
            else if (requestPageFullscreen) await requestPageFullscreen.call(fullscreenRoot);
        } catch (error) {
            showFullscreenError();
        }
    }

    document.addEventListener('fullscreenchange', updateFullscreenButton);
    document.addEventListener('webkitfullscreenchange', updateFullscreenButton);
    document.addEventListener('fullscreenerror', showFullscreenError);
    document.addEventListener('webkitfullscreenerror', showFullscreenError);

    // Once attached to Web Audio, a media element keeps using that output path
    // even when the spectrum is hidden. Keep iOS 12 on native playback.
    const useNativeAudio = /\b(?:CPU (?:iPhone )?OS|iPhone OS) 12[_.]/.test(navigator.userAgent);
    let visualizerOn = !useNativeAudio && localStorage.getItem('music_visualizer') !== 'off';
    let audioContext = null, analyser = null, frequencyData = null, visualizerFrame = 0;

    function toggleCoverZoom(force) {
        const open = typeof force === 'boolean' ? force : !expandedCover.classList.contains('open');
        expandedCover.classList.toggle('open', open);
        document.body.classList.toggle('cover-open', open);
        miniCover.setAttribute('aria-expanded', String(open));
        if (open) {
            largeCover.src = miniCover.src;
            expandedTitle.textContent = document.getElementById('play-title').textContent;
            if (visualizerOn && !audio.paused) ensureVisualizer();
            startVisualizer();
        } else {
            stopVisualizer();
            miniCover.focus && miniCover.focus();
        }
    }

    function toggleVisualizer() {
        if (useNativeAudio) return;
        visualizerOn = !visualizerOn;
        localStorage.setItem('music_visualizer', visualizerOn ? 'on' : 'off');
        updateVisualizerUI();
        if (visualizerOn && !audio.paused) ensureVisualizer();
        startVisualizer();
    }

    function updateVisualizerUI() {
        visualizerButton.classList.toggle('active', visualizerOn);
        visualizerButton.setAttribute('aria-pressed', String(visualizerOn));
        spectrumCanvas.hidden = !visualizerOn;
        if (!visualizerOn) stopVisualizer();
    }

    // One MediaElementSource per audio element. Audio continues to use native controls.
    function ensureVisualizer() {
        if (useNativeAudio) return;
        if (!visualizerOn || audioContext) {
            if (audioContext && audioContext.state === 'suspended') audioContext.resume().catch(() => {});
            return;
        }
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (!AudioContextClass) {
            visualizerOn = false;
            updateVisualizerUI();
            return;
        }
        try {
            audioContext = new AudioContextClass();
            analyser = audioContext.createAnalyser();
            analyser.fftSize = 1024;
            analyser.smoothingTimeConstant = .8;
            const source = audioContext.createMediaElementSource(audio);
            source.connect(analyser);
            analyser.connect(audioContext.destination);
            frequencyData = new Uint8Array(analyser.frequencyBinCount);
            if (audioContext.state === 'suspended') audioContext.resume().catch(() => {});
        } catch (e) {
            visualizerOn = false;
            updateVisualizerUI();
        }
    }

    function stopVisualizer() {
        if (visualizerFrame) cancelAnimationFrame(visualizerFrame);
        visualizerFrame = 0;
    }

    function startVisualizer() {
        stopVisualizer();
        if (!visualizerOn || !expandedCover.classList.contains('open') ||
            !analyser || audio.paused || document.hidden) return;
        const draw = () => {
            if (!visualizerOn || audio.paused || !expandedCover.classList.contains('open') || document.hidden) {
                visualizerFrame = 0;
                return;
            }
            const bounds = spectrumCanvas.getBoundingClientRect();
            if (!bounds.width || !bounds.height) { visualizerFrame = requestAnimationFrame(draw); return; }
            const dpr = Math.min(window.devicePixelRatio || 1, 2);
            const width = Math.round(bounds.width * dpr), height = Math.round(bounds.height * dpr);
            if (spectrumCanvas.width !== width || spectrumCanvas.height !== height) {
                spectrumCanvas.width = width; spectrumCanvas.height = height;
            }
            const ctx = spectrumCanvas.getContext('2d');
            if (!ctx) { visualizerFrame = 0; return; }
            analyser.getByteFrequencyData(frequencyData);
            ctx.clearRect(0, 0, width, height);
            ctx.fillStyle = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim() || '#ff9900';
            const count = 40, gap = Math.max(2, width * .006), barWidth = (width - gap * (count - 1)) / count;
            for (let i = 0; i < count; i++) {
                const lower = Math.floor(Math.pow(i / count, 1.7) * (frequencyData.length - 1));
                const upper = Math.max(lower + 1, Math.floor(Math.pow((i + 1) / count, 1.7) * frequencyData.length));
                let peak = 0;
                for (let j = lower; j < Math.min(upper, frequencyData.length); j++) peak = Math.max(peak, frequencyData[j]);
                const barHeight = Math.max(2 * dpr, height * peak / 255);
                ctx.fillRect(i * (barWidth + gap), height - barHeight, barWidth, barHeight);
            }
            visualizerFrame = requestAnimationFrame(draw);
        };
        visualizerFrame = requestAnimationFrame(draw);
    }

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && expandedCover.classList.contains('open')) toggleCoverZoom(false);
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stopVisualizer();
        else startVisualizer();
    });
    audio.addEventListener('play', () => {
        setNextAvailable(true);
        if (visualizerOn && expandedCover.classList.contains('open')) ensureVisualizer();
        startVisualizer();
    });
    audio.addEventListener('pause', stopVisualizer);
    audio.addEventListener('ended', stopVisualizer);
    visualizerButton.hidden = useNativeAudio;
    updateVisualizerUI();

    applyTheme(localStorage.getItem('music_theme') === 'light');
    setView(localStorage.getItem('music_view_mode') || 'view-square');

    function toggleShuffle() { isShuffle = !isShuffle; document.getElementById('shuf-btn').classList.toggle('active', isShuffle); }
    function toggleRepeat() {
        repeatMode = (repeatMode + 1) % 3;
        document.getElementById('rep-btn').innerText = ["OFF", "ALL REPEAT", "ONE REPEAT"][repeatMode];
        document.getElementById('rep-btn').classList.toggle('active', repeatMode !== 0);
    }

    <?php if ($hasQR): ?>
    function toggleQR() {
        const box = document.getElementById('qr-box');
        if (!qrcode) qrcode = new QRCode(document.getElementById("qrcode"), { text: window.location.href, width: 160, height: 160 });
        if (box.style.display === 'none' || box.style.display === '') {
            qrcode.makeCode(window.location.href);
            box.style.display = 'block';
        } else { box.style.display = 'none'; }
    }
    <?php endif; ?>

    function parseLrc(text) {
        const entries = [];
        let offsetMs = 0;
        const lines = String(text || '').replace(/\r\n?/g, '\n').split('\n');

        for (const rawLine of lines) {
            const offsetMatch = rawLine.match(/^\s*\[offset:([+-]?\d+)\]\s*$/i);
            if (offsetMatch) {
                offsetMs = parseInt(offsetMatch[1], 10) || 0;
                continue;
            }

            const timeTagRe = /\[(\d{1,3}):(\d{2})(?:[.:](\d{1,3}))?\]/g;
            const lyricText = rawLine.replace(timeTagRe, '').trim();
            let match;

            while ((match = timeTagRe.exec(rawLine)) !== null) {
                const minutes = parseInt(match[1], 10);
                const seconds = parseInt(match[2], 10);
                const frac = match[3] || '0';
                const fractionSeconds = parseInt(frac.padEnd(3, '0').slice(0, 3), 10) / 1000;

                entries.push({
                    time: minutes * 60 + seconds + fractionSeconds,
                    text: lyricText || '♪'
                });
            }
        }

        const offsetSeconds = offsetMs / 1000;
        return entries
            .map(item => ({ ...item, time: Math.max(0, item.time + offsetSeconds) }))
            .sort((a, b) => a.time - b.time);
    }

    function updateLyricsVisibility() {
        const hasLyrics = lyricsContent.childElementCount > 0;
        lyricsToggle.hidden = !hasLyrics;
        lyricsBox.hidden = !hasLyrics || !lyricsVisible;
        lyricsToggle.setAttribute('aria-expanded', String(!lyricsBox.hidden));
    }

    function toggleLyricsPanel(fromPanel = false) {
        lyricsVisible = !lyricsVisible;
        localStorage.setItem('music_lyrics', lyricsVisible ? 'on' : 'off');
        updateLyricsVisibility();
        if (lyricsVisible) updateSyncedLyrics(true);
        if (fromPanel) lyricsToggle.focus();
    }

    function resetLyrics() {
        syncedLyrics = [];
        currentLyricIndex = -1;
        lyricsFollow = true;
        lyricsFocus = false;
        lyricsBox.classList.remove('focus-mode');
        lyricsFollowBtn.classList.add('active');
        lyricsFocusBtn.classList.remove('active');
        lyricsReturnBtn.style.display = 'none';
        lyricsContent.innerHTML = '';
        lyricsContent.classList.remove('plain-mode');
        lyricsStatus.textContent = 'LYRICS';
        updateLyricsVisibility();
    }

    function renderSyncedLyrics(entries) {
        resetLyrics();
        syncedLyrics = entries;
        lyricsStatus.textContent = 'SYNCED LYRICS';

        const fragment = document.createDocumentFragment();

        entries.forEach((entry, index) => {
            const line = document.createElement('div');
            line.className = 'lyric-line';
            line.dataset.index = index;
            line.dataset.time = entry.time;
            line.textContent = entry.text;

            line.addEventListener('click', () => {
                audio.currentTime = entry.time;
                if (audio.paused) audio.play();
                resumeLyricsFollow();
                updateSyncedLyrics(true);
            });

            fragment.appendChild(line);
        });

        lyricsContent.appendChild(fragment);
        updateLyricsVisibility();
        updateSyncedLyrics(true);
    }

    function renderPlainLyrics(text) {
        resetLyrics();
        lyricsStatus.textContent = 'ID3 LYRICS';
        lyricsContent.classList.add('plain-mode');

        let normalized = String(text == null ? '' : text);

        // Preserve line breaks from ID3/USLT regardless of whether the tag uses
        // CRLF, CR, LF, or contains escaped "\\n" sequences.
        normalized = normalized.replace(/\r\n?/g, '\n');
        if (!normalized.includes('\n') && normalized.includes('\\n')) {
            normalized = normalized.replace(/\\n/g, '\n');
        }

        const plain = document.createElement('div');
        plain.className = 'plain-lyrics';
        plain.textContent = normalized;

        lyricsContent.appendChild(plain);
        updateLyricsVisibility();
    }

    function findCurrentLyricIndex(time) {
        let lo = 0;
        let hi = syncedLyrics.length - 1;
        let answer = -1;

        while (lo <= hi) {
            const mid = (lo + hi) >> 1;

            if (syncedLyrics[mid].time <= time + 0.05) {
                answer = mid;
                lo = mid + 1;
            } else {
                hi = mid - 1;
            }
        }

        return answer;
    }

    function updateSyncedLyrics(forceScroll = false) {
        if (lyricsBox.hidden || !syncedLyrics.length) return;

        const nextIndex = findCurrentLyricIndex(audio.currentTime || 0);
        if (nextIndex === currentLyricIndex && !forceScroll) return;

        currentLyricIndex = nextIndex;

        const lines = lyricsContent.querySelectorAll('.lyric-line');
        lines.forEach((line, index) => {
            line.classList.toggle('current', index === currentLyricIndex);
            line.classList.toggle('past', index < currentLyricIndex);
        });

        if (lyricsFollow && currentLyricIndex >= 0) {
            const current = lines[currentLyricIndex];
            if (current) {
                lyricsProgrammaticScroll = true;

                // Scroll only the lyric body. scrollIntoView() can also move
                // ancestor containers, which may clip the toolbar at the top.
                const targetTop =
                    current.offsetTop
                    - (lyricsContent.clientHeight / 2)
                    + (current.offsetHeight / 2);

                requestAnimationFrame(() => {
                    lyricsContent.scrollTop = Math.max(0, targetTop);
                });

                window.setTimeout(() => {
                    lyricsProgrammaticScroll = false;
                }, 500);
            }
        }
    }

    function pauseLyricsFollow() {
        if (!syncedLyrics.length) return;
        lyricsFollow = false;
        lyricsFollowBtn.classList.remove('active');
        lyricsReturnBtn.style.display = 'block';
    }

    function resumeLyricsFollow() {
        if (!syncedLyrics.length) return;
        lyricsFollow = true;
        lyricsFollowBtn.classList.add('active');
        lyricsReturnBtn.style.display = 'none';
        updateSyncedLyrics(true);
    }

    function toggleLyricsFocus() {
        lyricsFocus = !lyricsFocus;
        lyricsBox.classList.toggle('focus-mode', lyricsFocus);
        lyricsFocusBtn.classList.toggle('active', lyricsFocus);

        if (lyricsFollow) updateSyncedLyrics(true);
    }

    lyricsContent.addEventListener('wheel', () => {
        if (!lyricsProgrammaticScroll) pauseLyricsFollow();
    }, { passive: true });

    lyricsContent.addEventListener('touchmove', () => {
        if (!lyricsProgrammaticScroll) pauseLyricsFollow();
    }, { passive: true });

    audio.addEventListener('timeupdate', () => updateSyncedLyrics(false));
    audio.addEventListener('seeked', () => updateSyncedLyrics(true));
    audio.addEventListener('error', () => {
        if (!audio.error || currentIndex < 0) return;
        nextSong = null;
        setNextAvailable(false);
        const title = document.getElementById('play-title');
        const message = audio.error.code === 4 ? 'Audio format or source unavailable' : 'Playback error';
        title.textContent = message + ' — ' + expandedTitle.textContent;
    });

    function updateSongList() {
        const current = playingAlbum && playingAlbum.tracks[currentIndex];
        const queued = nextSong && nextSong.album.tracks[nextSong.index];
        folderView.querySelectorAll('.song').forEach(row => {
            const button = row.querySelector('.song-next');
            const isQueued = Boolean(queued && nextSong.album.key === visibleAlbum.key && queued.src === row.dataset.src);
            row.classList.toggle('playing', Boolean(current && playingAlbum.key === visibleAlbum.key && current.src === row.dataset.src));
            button.disabled = !nextAvailable;
            button.setAttribute('aria-pressed', String(isQueued));
            button.textContent = isQueued ? '✓ NEXT' : 'NEXT';
        });
        playingFolder.hidden = !playingAlbum || playingAlbum.key === visibleAlbum.key;
        if (playingAlbum) playingFolder.href = playingAlbum.url;
        queuedButton.hidden = !queued;
        queuedButton.textContent = queued ? 'NEXT: ' + queued.name + ' ×' : '';
        queuedButton.title = queued ? 'Cancel next track: ' + queued.name : '';
        queuedButton.setAttribute('aria-label', queuedButton.title);
    }

    function setNextAvailable(available) {
        nextAvailable = available;
        updateSongList();
    }

    function clearNextSong() {
        nextSong = null;
        updateSongList();
    }

    function toggleNextSong(index) {
        const isQueued = nextSong && nextSong.album.key === visibleAlbum.key &&
            nextSong.album.tracks[nextSong.index].src === visibleAlbum.tracks[index].src;
        nextSong = isQueued ? null : {album: visibleAlbum, index};
        updateSongList();
    }

    async function playSong(idx, album = visibleAlbum) {
        nextSong = null;
        const request = ++lyricsRequest;
        playingAlbum = album;
        currentIndex = idx;
        setNextAvailable(true);
        const {name: songName, src: songSrc} = album.tracks[idx];
        playerBar.hidden = false;
        miniCover.src = album.cover;
        document.getElementById('play-title').textContent = songName;
        expandedTitle.textContent = songName;
        largeCover.src = miniCover.src;
        document.title = `${songName} // mp3-dana`;
        if (visualizerOn && expandedCover.classList.contains('open')) ensureVisualizer();
        audio.src = songSrc.split('/').map(encodeURIComponent).join('/');
        audio.play().catch(() => {});

        resetLyrics();

        try {
            const res = await fetch(`?root=${encodeURIComponent(album.root)}&info=${encodeURIComponent(songSrc)}`);
            const data = await res.json();
            if (request !== lyricsRequest) return;

            if (data.lrc && data.lrc.trim().length > 0) {
                const parsed = parseLrc(data.lrc);

                if (parsed.length > 0) {
                    renderSyncedLyrics(parsed);
                } else if (data.lyrics && data.lyrics.trim().length > 0) {
                    renderPlainLyrics(data.lyrics);
                }
            } else if (data.lyrics && data.lyrics.trim().length > 0) {
                renderPlainLyrics(data.lyrics);
            }
        } catch(e) {
            if (request !== lyricsRequest) return;
            resetLyrics();
        }
    }

    audio.onended = () => {
        if (nextSong) { playSong(nextSong.index, nextSong.album); return; }
        if (repeatMode === 2) { playSong(currentIndex, playingAlbum); return; }
        const trackCount = playingAlbum.tracks.length;
        if (isShuffle) { playSong(Math.floor(Math.random() * trackCount), playingAlbum); return; }
        const next = currentIndex + 1;
        if (next < trackCount) playSong(next, playingAlbum);
        else if (repeatMode === 1) playSong(0, playingAlbum);
        else setNextAvailable(false);
    };
</script>
</body>
</html>
