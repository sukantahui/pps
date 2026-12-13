<?php
declare(strict_types=1);

@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
header('Cache-Control: ' . ($forceRefresh ? 'no-store' : 'public, max-age=1200'));

$cacheFile = sys_get_temp_dir() . '/pps_albums_manifest_cache.json';
$cacheTtlSeconds = 1200; // 20 minutes

if (!$forceRefresh && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtlSeconds) {
    $cached = @file_get_contents($cacheFile);
    if ($cached !== false && $cached !== '') {
        echo $cached;
        exit;
    }
}

/**
 * @return array{status: int, body: ?string}
 */
function httpGetWithStatus(string $url): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER => [
                'Cache-Control: no-cache',
                'Pragma: no-cache',
            ],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        if ($status === 401 || $status === 403 || str_contains($finalUrl, 'accounts.google.com')) {
            return ['status' => $status >= 400 ? $status : 401, 'body' => null];
        }
        if ($body !== false && $status >= 200 && $status < 400) {
            return ['status' => $status, 'body' => (string) $body];
        }
        if ($status >= 400) {
            return ['status' => $status, 'body' => null];
        }
    }

    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 20,
                'follow_location' => 1,
                'ignore_errors' => true,
                'header' => "User-Agent: Mozilla/5.0\r\nCache-Control: no-cache\r\n",
            ],
        ]);
        $http_response_header = [];
        $body = @file_get_contents($url, false, $ctx);
        $fopenStatus = 0;
        foreach ($http_response_header as $hdr) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', $hdr, $m)) {
                $fopenStatus = (int) $m[1];
            }
        }
        if ($fopenStatus === 401 || $fopenStatus === 403 || (is_string($body) && str_contains($body, 'accounts.google.com/v3/signin'))) {
            return ['status' => $fopenStatus >= 400 ? $fopenStatus : 401, 'body' => null];
        }
        if ($body !== false && $fopenStatus >= 200 && $fopenStatus < 400) {
            return ['status' => $fopenStatus, 'body' => (string) $body];
        }
        if ($fopenStatus >= 400) {
            return ['status' => $fopenStatus, 'body' => null];
        }
    }

    return ['status' => 0, 'body' => null];
}

function httpGetText(string $url): ?string
{
    $res = httpGetWithStatus($url);
    return $res['body'];
}

function extractFolderId(?string $urlOrId): string
{
    if (!$urlOrId) {
        return '';
    }
    if (preg_match('/\/folders\/([a-zA-Z0-9_-]+)/', $urlOrId, $m)) {
        return $m[1];
    }
    return trim($urlOrId);
}

function slugifyName(string $name): string
{
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

function decodeHtml(string $value): string
{
    return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * @param mixed $rawItem
 * @return array<string, mixed>
 */
function normalizeAlbumEntry(mixed $rawItem): array
{
    if (is_string($rawItem)) {
        $url = trim($rawItem);
        return $url !== '' ? ['driveFolderUrl' => $url] : [];
    }
    if (!is_array($rawItem) || array_is_list($rawItem)) {
        return [];
    }
    $url = trim((string) ($rawItem['driveFolderUrl'] ?? $rawItem['folderUrl'] ?? $rawItem['url'] ?? $rawItem['link'] ?? ''));
    $id = trim((string) ($rawItem['driveFolderId'] ?? $rawItem['folderId'] ?? ''));
    if ($url !== '') {
        $rawItem['driveFolderUrl'] = $url;
    }
    if ($id !== '') {
        $rawItem['driveFolderId'] = $id;
    }
    return $rawItem;
}

function fetchDriveFolderTitle(string $folderId): string
{
    if ($folderId === '') {
        return '';
    }
    $html = httpGetText('https://drive.google.com/drive/folders/' . urlencode($folderId) . '?_nc=' . time());
    if ($html === null) {
        return '';
    }
    if (preg_match('/<title>([^<]+)<\/title>/i', $html, $m)) {
        $cleaned = preg_replace('/\s*(?:-|–|—)\s*Google Drive\s*$/i', '', decodeHtml($m[1])) ?? $m[1];
        return trim($cleaned);
    }
    return '';
}

/**
 * @param array<string, mixed> $cfg
 * @return array<int, string>
 */
function collectRootFolderCandidates(array $cfg): array
{
    $candidates = [];
    $listKeys = ['rootFolderUrls', 'rootFolders', 'folders', 'folderUrls', 'folderLinks', 'albumFolders'];
    foreach ($listKeys as $key) {
        if (!empty($cfg[$key]) && is_array($cfg[$key])) {
            foreach ($cfg[$key] as $u) {
                $norm = normalizeAlbumEntry($u);
                $val = trim((string) ($norm['driveFolderId'] ?? $norm['driveFolderUrl'] ?? ''));
                if ($val !== '') {
                    $candidates[] = $val;
                }
            }
        }
    }
    if (!empty($cfg['rootFolderId']) || !empty($cfg['rootFolderUrl'])) {
        $val = trim((string) ($cfg['rootFolderId'] ?? $cfg['rootFolderUrl']));
        if ($val !== '') {
            $candidates[] = $val;
        }
    }
    return $candidates;
}

function isCoverFilename(?string $name): bool
{
    if (!$name) {
        return false;
    }
    $trimmed = trim($name);
    $stem = preg_replace('/\.[^.]+$/', '', $trimmed) ?? $trimmed;
    return (bool) preg_match('/_cover$/i', $stem) || (bool) preg_match('/_cover$/i', $trimmed);
}

function getConfigJsonPriority(?string $name): int
{
    $lower = strtolower(trim((string) $name));
    if ($lower === 'album.json') {
        return 3;
    }
    if ($lower === 'album.sample.json') {
        return 2;
    }
    if ($lower !== '' && substr($lower, -5) === '.json') {
        return 1;
    }
    return 0;
}

function getRegistryJsonPriority(?string $name): int
{
    $lower = strtolower(trim((string) $name));
    if ($lower === 'albums.json') {
        return 5;
    }
    if ($lower === 'album_details.json' || $lower === 'albums.config.json') {
        return 4;
    }
    if ($lower === 'album.json') {
        return 2;
    }
    if ($lower !== '' && substr($lower, -5) === '.json') {
        return 1;
    }
    return 0;
}

function isNonImageFile(?string $name): bool
{
    if (!$name) {
        return false;
    }
    return (bool) preg_match('/\.(?:json|txt|md|pdf|zip|rar|csv|xml|html|ds_store)$/i', trim($name));
}

function isVideoFilename(?string $name): bool
{
    if (!$name) {
        return false;
    }
    return (bool) preg_match('/\.(?:mp4|mov|m4v|webm|mkv|avi|wmv|flv|3gp|mts|m2ts|mpeg|mpg|ogv)$/i', trim($name));
}

function resolveProtection(array $entry): array
{
    $key = trim((string) ($entry['accessKey'] ?? ''));
    $hash = $key !== '' ? hash('sha256', $key) : trim((string) ($entry['accessKeyHash'] ?? ''));
    if ($hash === '') {
        return ['isProtected' => false];
    }
    return [
        'isProtected' => true,
        'accessKeyHash' => $hash,
    ];
}

function fetchSubfoldersFromEmbedded(string $rootFolderId): array
{
    $url = 'https://drive.google.com/embeddedfolderview?id=' . urlencode($rootFolderId) . '&_nc=' . time() . '#list';
    $html = httpGetText($url);
    if ($html === null) {
        throw new RuntimeException('Failed to fetch root Google Drive folder.');
    }

    $blocks = explode('<div class="flip-entry"', $html);
    $seen = [];
    $folders = [];

    for ($i = 1, $len = count($blocks); $i < $len; $i++) {
        $block = $blocks[$i];
        if (!preg_match('/id="entry-([a-zA-Z0-9_-]{10,})"/', $block, $idMatch)) {
            continue;
        }
        if (!preg_match('/<div class="flip-entry-title">([^<]+)<\/div>/', $block, $titleMatch)) {
            continue;
        }
        $isFolder = strpos($block, '/drive/folders/') !== false || strpos($block, 'aria-label="Folder"') !== false;
        if (!$isFolder) {
            continue;
        }

        $id = $idMatch[1];
        if ($id === $rootFolderId || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;

        $name = trim(decodeHtml($titleMatch[1]));
        $folders[] = [
            'id' => $id,
            'name' => $name !== '' ? $name : $id,
        ];
    }

    return $folders;
}

function fetchEmbeddedAlbumOnce(string $folderId, ?callable $priorityFn = null): array
{
    $priorityResolver = $priorityFn ?? 'getConfigJsonPriority';
    $url = 'https://drive.google.com/embeddedfolderview?id=' . urlencode($folderId) . '&_nc=' . time() . '#list';
    $res = httpGetWithStatus($url);
    $html = $res['body'];
    if ($html === null) {
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new RuntimeException('Google Drive folder ' . $folderId . ' is private/restricted (HTTP ' . $res['status'] . ') — set sharing to "Anyone with the link -> Viewer".');
        }
        throw new RuntimeException('Failed to fetch Google Drive folder ' . $folderId . '.');
    }

    $blocks = explode('<div class="flip-entry"', $html);
    $seen = [];
    $images = [];
    $nestedFolders = [];
    $configJsonId = '';
    $configJsonName = '';
    $configPriority = 0;

    for ($i = 1, $len = count($blocks); $i < $len; $i++) {
        $block = $blocks[$i];
        if (!preg_match('/id="entry-([a-zA-Z0-9_-]{10,})"/', $block, $idMatch)) {
            continue;
        }
        if (!preg_match('/<div class="flip-entry-title">([^<]+)<\/div>/', $block, $titleMatch)) {
            continue;
        }

        $id = $idMatch[1];
        if ($id === $folderId || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;

        $cleanName = trim(decodeHtml($titleMatch[1]));

        if (strpos($block, '/drive/folders/') !== false || strpos($block, 'aria-label="Folder"') !== false) {
            $nestedFolders[] = [
                'id' => $id,
                'name' => $cleanName !== '' ? $cleanName : $id,
            ];
            continue;
        }

        $priority = (int) $priorityResolver($cleanName);
        if ($priority > 0) {
            if ($priority >= $configPriority) {
                $configPriority = $priority;
                $configJsonId = $id;
                $configJsonName = $cleanName;
            }
            continue;
        }

        if (isNonImageFile($cleanName)) {
            continue;
        }

        $isVideoEntry = strpos($block, 'type/video/') !== false || isVideoFilename($cleanName);
        $entryItem = [
            'id' => $id,
            'name' => $cleanName !== '' ? $cleanName : null,
        ];
        if ($isVideoEntry) {
            $entryItem['mediaType'] = 'video';
        }
        $images[] = $entryItem;
    }

    return [
        'images' => $images,
        'nestedFolders' => $nestedFolders,
        'configJsonId' => $configJsonId,
        'configJsonName' => $configJsonName,
    ];
}

function fetchAlbumEntriesFromEmbedded(string $folderId): array
{
    $allImages = [];
    $seenFileIds = [];
    $visitedFolders = [];
    $configJsonId = '';
    $configJsonName = '';

    $walk = static function (string $currentId, string $sectionName, int $depth) use (
        &$walk,
        &$allImages,
        &$seenFileIds,
        &$visitedFolders,
        &$configJsonId,
        &$configJsonName
    ): void {
        if ($depth > 4 || isset($visitedFolders[$currentId])) {
            return;
        }
        $visitedFolders[$currentId] = true;

        $result = fetchEmbeddedAlbumOnce($currentId);
        if ($depth === 0 && $result['configJsonId'] !== '') {
            $configJsonId = $result['configJsonId'];
            $configJsonName = $result['configJsonName'];
        }

        foreach ($result['images'] as $file) {
            if (isset($seenFileIds[$file['id']])) {
                continue;
            }
            $seenFileIds[$file['id']] = true;
            if ($sectionName !== '') {
                $file['section'] = $sectionName;
            }
            $allImages[] = $file;
        }

        foreach ($result['nestedFolders'] as $sub) {
            $nextSection = $sectionName !== '' ? ($sectionName . ' / ' . $sub['name']) : $sub['name'];
            $walk($sub['id'], $nextSection, $depth + 1);
        }
    };

    $walk($folderId, '', 0);

    return [
        'images' => $allImages,
        'configJsonId' => $configJsonId,
        'configJsonName' => $configJsonName,
    ];
}

function sanitizeRemoteMeta(array $remoteMeta, string $configJsonName, array $baseEntry): array
{
    $cleaned = $remoteMeta;
    $isSample = strtolower($configJsonName) === 'album.sample.json';
    $baseName = (string) ($baseEntry['albumName'] ?? $baseEntry['title'] ?? $baseEntry['id'] ?? '');

    if ($isSample && trim((string) ($cleaned['albumName'] ?? '')) === 'Album Title Here' && $baseName !== '') {
        unset($cleaned['albumName']);
    }
    if ($isSample && ($cleaned['accessKey'] ?? null) === '' && !empty($baseEntry['accessKey'])) {
        unset($cleaned['accessKey']);
    }

    return $cleaned;
}

function matchesCoverFolder(?string $section, string $coverPhotoFolder): bool
{
    $folder = strtolower(trim($coverPhotoFolder));
    if ($folder === '') {
        return true;
    }
    $sec = strtolower(trim((string) $section));
    if ($sec === '') {
        return false;
    }
    return $sec === $folder
        || substr($sec, -strlen('/ ' . $folder)) === '/ ' . $folder
        || substr($sec, -strlen('/' . $folder)) === '/' . $folder;
}

function findPhotoByCoverName(array $photos, string $coverPhotoName, string $coverPhotoFolder = ''): ?array
{
    $target = strtolower(trim($coverPhotoName));
    $folder = strtolower(trim($coverPhotoFolder));
    $pool = $folder !== ''
        ? array_values(array_filter($photos, static fn($p) => matchesCoverFolder($p['section'] ?? null, $folder)))
        : $photos;

    if ($target === '') {
        if ($folder === '' || count($pool) === 0) {
            return null;
        }
        foreach ($pool as $p) {
            if (isCoverFilename($p['name'])) {
                return $p;
            }
        }
        return $pool[0];
    }

    $targetStem = preg_replace('/\.[^.]+$/', '', $target) ?? $target;

    foreach ($pool as $photo) {
        $name = strtolower(trim((string) ($photo['name'] ?? '')));
        $stem = preg_replace('/\.[^.]+$/', '', $name) ?? $name;
        if ($name === $target || $stem === $targetStem || $stem === $targetStem . '_cover') {
            return $photo;
        }
    }
    return null;
}

try {
    $configCandidates = [
        __DIR__ . '/albums.config.json',
        dirname(__DIR__) . '/albums.config.json',
    ];
    $configPath = null;
    foreach ($configCandidates as $candidate) {
        if (is_file($candidate)) {
            $configPath = $candidate;
            break;
        }
    }

    if ($configPath === null) {
        http_response_code(500);
        echo json_encode(['error' => 'albums.config.json not found on server']);
        exit;
    }

    $config = json_decode((string) file_get_contents($configPath), true);
    if (!is_array($config)) {
        http_response_code(500);
        echo json_encode(['error' => 'Invalid albums.config.json']);
        exit;
    }

    $overridesByFolderId = [];
    foreach ($config['albums'] ?? [] as $rawOverride) {
        $item = normalizeAlbumEntry($rawOverride);
        if (count($item) === 0) {
            continue;
        }
        $fId = extractFolderId($item['driveFolderId'] ?? $item['driveFolderUrl'] ?? '');
        if ($fId !== '') {
            $overridesByFolderId[$fId] = $item;
        }
    }

    $activeConfig = $config;
    $registryFolderId = extractFolderId($config['registryFolderId'] ?? $config['registryFolderUrl'] ?? '');
    if ($registryFolderId !== '') {
        try {
            $regFolderData = fetchEmbeddedAlbumOnce($registryFolderId, 'getRegistryJsonPriority');
            if ($regFolderData['configJsonId'] !== '') {
                $regUrl = 'https://drive.google.com/uc?export=download&id=' . urlencode($regFolderData['configJsonId']) . '&_nc=' . time();
                $regRaw = httpGetText($regUrl);
                if ($regRaw !== null) {
                    $decodedReg = json_decode(ltrim($regRaw, "\xEF\xBB\xBF"), true);
                    if (is_array($decodedReg)) {
                        $regObj = array_is_list($decodedReg) ? ['albums' => $decodedReg] : $decodedReg;
                        $hasAlbumsList = isset($regObj['albums']) && is_array($regObj['albums']);
                        $hasRootsList = count(collectRootFolderCandidates($regObj)) > 0;
                        if ($hasAlbumsList || $hasRootsList) {
                            $activeConfig = $regObj;
                        }
                    }
                }
            }
        } catch (Throwable $regErr) {
            // Fall back to local albums.config.json cleanly
        }
    }

    $studioName = (string) ($activeConfig['studioName'] ?? $config['studioName'] ?? 'Penta Prism Studio');
    $explicitEntries = [];
    $autoDiscoveredRoots = [];
    $seenExplicitFolders = [];
    $usedSlugs = [];
    $syncWarnings = [];

    foreach ($activeConfig['albums'] ?? [] as $rawItem) {
        $item = normalizeAlbumEntry($rawItem);
        if (count($item) === 0) {
            continue;
        }
        $fId = extractFolderId($item['driveFolderId'] ?? $item['driveFolderUrl'] ?? '');
        if ($fId === '' && empty($item['id']) && empty($item['albumName']) && empty($item['title'])) {
            continue;
        }
        $localDefault = ($fId !== '' && isset($overridesByFolderId[$fId])) ? $overridesByFolderId[$fId] : [];
        $mergedCheck = array_merge($localDefault, $item);
        $isBareLinkEntry = $fId !== ''
            && empty($mergedCheck['isSingleAlbum'])
            && empty($mergedCheck['albumName'])
            && empty($mergedCheck['title'])
            && empty($mergedCheck['accessKey'])
            && empty($mergedCheck['accessKeyHash']);

        if ($isBareLinkEntry) {
            try {
                $probe = fetchEmbeddedAlbumOnce($fId);
                if (count($probe['images'] ?? []) === 0 && ($probe['configJsonId'] ?? '') === '' && count($probe['nestedFolders'] ?? []) > 0) {
                    $autoDiscoveredRoots[] = $fId;
                    continue;
                }
            } catch (Throwable $probeErr) {
                // Fall through to normal single-album resolution
            }
        }

        $localDefault = ($fId !== '' && isset($overridesByFolderId[$fId])) ? $overridesByFolderId[$fId] : [];
        $mergedItem = array_merge($localDefault, $item);
        if (empty($mergedItem['accessKey']) && empty($mergedItem['accessKeyHash']) && !empty($localDefault['accessKey'])) {
            $mergedItem['accessKey'] = $localDefault['accessKey'];
        }
        $resolvedAlbumName = trim((string) ($mergedItem['albumName'] ?? $mergedItem['title'] ?? ''));
        if ($resolvedAlbumName === '' && $fId !== '') {
            $resolvedAlbumName = fetchDriveFolderTitle($fId);
            if ($resolvedAlbumName !== '') {
                $mergedItem['albumName'] = $resolvedAlbumName;
            }
        }
        $baseSlug = (string) ($mergedItem['slug'] ?? '');
        if ($baseSlug === '') {
            $baseSlug = slugifyName((string) ($mergedItem['albumName'] ?? $mergedItem['title'] ?? ''));
        }
        if ($baseSlug === '') {
            $baseSlug = $fId !== '' ? $fId : (string) ($mergedItem['id'] ?? 'album');
        }
        $slug = $baseSlug;
        if (isset($usedSlugs[$slug])) {
            $slug = $baseSlug . '-' . strtolower(substr($fId !== '' ? $fId : 'dup', 0, 6));
        }
        $usedSlugs[$slug] = true;
        $mergedItem['id'] = $mergedItem['id'] ?? $slug;
        $mergedItem['slug'] = $slug;
        if ($fId !== '') {
            $seenExplicitFolders[$fId] = true;
            $mergedItem['driveFolderId'] = $fId;
            if (empty($mergedItem['driveFolderUrl'])) {
                $mergedItem['driveFolderUrl'] = 'https://drive.google.com/drive/folders/' . $fId;
            }
        }
        $explicitEntries[] = $mergedItem;
    }

    $rootFolderCandidates = array_merge(collectRootFolderCandidates($activeConfig), $autoDiscoveredRoots);

    $discoveredEntries = [];
    $seenRoots = [];
    foreach ($rootFolderCandidates as $rootUrl) {
        $rootFolderId = extractFolderId($rootUrl);
        if ($rootFolderId === '' || isset($seenRoots[$rootFolderId])) {
            continue;
        }
        $seenRoots[$rootFolderId] = true;
        try {
            $topLevel = fetchEmbeddedAlbumOnce($rootFolderId);
            $foldersToAdd = $topLevel['nestedFolders'] ?? [];
            if (count($topLevel['images'] ?? []) > 0 || ($topLevel['configJsonId'] ?? '') !== '') {
                $directTitle = fetchDriveFolderTitle($rootFolderId);
                $foldersToAdd = [[
                    'id' => $rootFolderId,
                    'name' => $directTitle !== '' ? $directTitle : $rootFolderId,
                ]];
            }
            foreach ($foldersToAdd as $folder) {
                if (isset($seenExplicitFolders[$folder['id']])) {
                    continue;
                }
                $seenExplicitFolders[$folder['id']] = true;
                $override = $overridesByFolderId[$folder['id']] ?? [];
                $baseSlug = (string) ($override['slug'] ?? '');
                if ($baseSlug === '') {
                    $baseSlug = slugifyName($folder['name']);
                }
                if ($baseSlug === '') {
                    $baseSlug = $folder['id'];
                }
                $slug = $baseSlug;
                if (isset($usedSlugs[$slug])) {
                    $slug = $baseSlug . '-' . strtolower(substr($folder['id'], 0, 6));
                }
                $usedSlugs[$slug] = true;

                $discoveredEntries[] = array_merge([
                    'id' => $override['id'] ?? $slug,
                    'slug' => $slug,
                    'albumName' => $override['albumName'] ?? $folder['name'],
                    'category' => 'Gallery',
                    'date' => '',
                    'location' => '',
                    'description' => 'Curated photographic series from ' . $studioName . '.',
                    'featured' => true,
                ], $override, [
                    'driveFolderId' => $folder['id'],
                    'driveFolderUrl' => 'https://drive.google.com/drive/folders/' . $folder['id'],
                ]);
            }
        } catch (Throwable $rootErr) {
            $syncWarnings[] = 'Root folder ' . $rootFolderId . ': ' . $rootErr->getMessage();
        }
    }

    $albumEntries = array_merge($explicitEntries, $discoveredEntries);

    $syncedAlbums = [];
    foreach ($albumEntries as $entry) {
        $baseName = (string) ($entry['albumName'] ?? $entry['title'] ?? $entry['id'] ?? '');
        $folderId = extractFolderId($entry['driveFolderId'] ?? $entry['driveFolderUrl'] ?? '');
        if ($folderId === '') {
            continue;
        }

        try {
        $folderData = fetchAlbumEntriesFromEmbedded($folderId);
        $remoteMeta = [];
        if ($folderData['configJsonId'] !== '') {
            $jsonUrl = 'https://drive.google.com/uc?export=download&id=' . urlencode($folderData['configJsonId']) . '&_nc=' . time();
            $rawJson = httpGetText($jsonUrl);
            if ($rawJson !== null) {
                $decoded = json_decode(ltrim($rawJson, "\xEF\xBB\xBF"), true);
                if (is_array($decoded)) {
                    $remoteMeta = sanitizeRemoteMeta($decoded, $folderData['configJsonName'], $entry);
                }
            }
        }

        $merged = array_merge($entry, $remoteMeta);
        if (($merged['visible'] ?? true) === false) {
            continue;
        }

        $albumTitle = trim((string) ($merged['albumName'] ?? $merged['title'] ?? $baseName));
        if ($albumTitle === '') {
            $albumTitle = $baseName;
        }

        $files = $folderData['images'];
        $sortOrder = (string) ($merged['sortOrder'] ?? '');
        if ($sortOrder === 'name-asc') {
            usort($files, static fn($a, $b) => strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        } elseif ($sortOrder === 'name-desc') {
            usort($files, static fn($a, $b) => strnatcasecmp((string) ($b['name'] ?? ''), (string) ($a['name'] ?? '')));
        }

        $photos = [];
        foreach ($files as $idx => $file) {
            $id = $file['id'];
            $fallbackName = 'Frame ' . str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT);
            $photoName = $file['name'] ?: $fallbackName;
            $isVideo = ($file['mediaType'] ?? '') === 'video' || isVideoFilename($photoName);
            $photoItem = [
                'id' => $id,
                'name' => $photoName,
                'index' => $idx,
                'thumbUrl' => 'https://lh3.googleusercontent.com/d/' . $id . '=w800',
                'mediumUrl' => 'https://lh3.googleusercontent.com/d/' . $id . '=w1200',
                'fullUrl' => 'https://lh3.googleusercontent.com/d/' . $id . '=w2048',
                'fallbackUrl' => 'https://drive.google.com/thumbnail?id=' . $id . '&sz=w1000',
                'downloadUrl' => 'https://drive.google.com/uc?export=download&id=' . $id,
            ];
            if ($isVideo) {
                $photoItem['mediaType'] = 'video';
                $photoItem['previewUrl'] = 'https://drive.google.com/file/d/' . $id . '/preview';
            }
            if (!empty($file['section'])) {
                $photoItem['section'] = (string) $file['section'];
            }
            $photos[] = $photoItem;
        }

        $hasCoverHint = !empty($merged['coverPhotoName']) || !empty($merged['coverPhotoFolder']);
        $namedCover = $hasCoverHint
            ? findPhotoByCoverName(
                $photos,
                (string) ($merged['coverPhotoName'] ?? ''),
                (string) ($merged['coverPhotoFolder'] ?? '')
            )
            : null;
        $suffixCover = null;
        foreach ($photos as $p) {
            if (isCoverFilename($p['name'])) {
                $suffixCover = $p;
                break;
            }
        }
        $firstImageId = $photos[0]['id'] ?? '';
        foreach ($photos as $p) {
            if (($p['mediaType'] ?? 'image') !== 'video') {
                $firstImageId = $p['id'];
                break;
            }
        }
        $coverFileId = $namedCover['id']
            ?? $suffixCover['id']
            ?? (!empty($merged['coverFileId']) ? (string) $merged['coverFileId'] : $firstImageId);
        $coverUrl = $coverFileId !== '' ? 'https://lh3.googleusercontent.com/d/' . $coverFileId . '=w1200' : '';

        $highlights = [];
        if (!empty($merged['highlights']) && is_array($merged['highlights'])) {
            foreach ($merged['highlights'] as $h) {
                $str = trim((string) $h);
                if ($str !== '') {
                    $highlights[] = $str;
                }
            }
        }

        $defaultLayout = (($merged['defaultLayout'] ?? '') === 'grid') ? 'grid' : 'masonry';
        $protection = resolveProtection($merged);

        $albumObj = [
            'id' => (string) $entry['id'],
            'slug' => (string) ($merged['slug'] ?? $entry['slug'] ?? $entry['id']),
            'albumName' => $albumTitle,
            'title' => $albumTitle,
            'category' => (string) ($merged['category'] ?? 'Gallery'),
            'date' => (string) ($merged['date'] ?? ''),
            'location' => (string) ($merged['location'] ?? ''),
            'description' => (string) ($merged['description'] ?? ''),
            'driveFolderId' => $folderId,
            'driveFolderUrl' => 'https://drive.google.com/drive/folders/' . $folderId,
            'coverFileId' => (string) $coverFileId,
            'coverUrl' => $coverUrl,
            'featured' => (bool) ($merged['featured'] ?? true),
            'defaultLayout' => $defaultLayout,
            'allowDownload' => ($merged['allowDownload'] ?? true) !== false,
            'allowWhatsApp' => ($merged['allowWhatsApp'] ?? true) !== false,
            'photoCount' => count($photos),
            'syncedAt' => gmdate('c'),
            'photos' => $photos,
        ];

        $eventName = trim((string) ($merged['event'] ?? $merged['eventName'] ?? ''));
        if ($eventName !== '') {
            $albumObj['event'] = $eventName;
        }
        $storyText = trim((string) ($merged['story'] ?? $merged['eventDetails'] ?? $merged['longDescription'] ?? ''));
        if ($storyText !== '') {
            $albumObj['story'] = $storyText;
        }
        if (count($highlights) > 0) {
            $albumObj['highlights'] = $highlights;
        }
        if (!empty($merged['photographer'])) {
            $albumObj['photographer'] = (string) $merged['photographer'];
        }
        if (!empty($merged['driveAccount'])) {
            $albumObj['driveAccount'] = (string) $merged['driveAccount'];
        }

        $syncedAlbums[] = array_merge($albumObj, $protection);
        } catch (Throwable $albumErr) {
            $syncWarnings[] = 'Skipped "' . ($baseName !== '' ? $baseName : $folderId) . '" (' . $folderId . '): ' . $albumErr->getMessage();
        }
    }

    if (count($syncedAlbums) === 0 && (count($albumEntries) > 0 || count($rootFolderCandidates) > 0)) {
        if (is_file($cacheFile)) {
            $fallbackCached = @file_get_contents($cacheFile);
            if ($fallbackCached !== false && $fallbackCached !== '') {
                echo $fallbackCached;
                exit;
            }
        }
        http_response_code(502);
        echo json_encode([
            'error' => 'No albums resolved from Google Drive; keeping client cached manifest.',
        ]);
        exit;
    }

    $manifest = [
        'studioName' => $studioName,
        'generatedAt' => gmdate('c'),
        'albums' => $syncedAlbums,
    ];
    if (count($syncWarnings) > 0) {
        $manifest['warnings'] = $syncWarnings;
    }

    $jsonOut = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($jsonOut === false) {
        throw new RuntimeException('Failed to encode manifest JSON');
    }

    @file_put_contents($cacheFile, $jsonOut);
    echo $jsonOut;
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
    ]);
}
