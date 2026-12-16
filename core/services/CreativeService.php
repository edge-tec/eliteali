<?php
require_once __DIR__ . '/AuditService.php';

/**
 * Enterprise Creatives & Marketing Assets Management Service.
 * Enforces strict upload security:
 * - Magic-byte + MIME signature validation (PNG, JPG, WebP, GIF, ZIP)
 * - Executable extension & PHP tag blocklist
 * - HTML5 ZIP slip & executable entry scanning
 * - Path traversal containment
 * - HTML sanitization (Stored XSS prevention)
 * - Sandboxed HTML5 iframe isolation
 * - Authorization verification for downloads
 */
class CreativeService {

    public const MAX_UPLOAD_BYTES = 10485760; // 10 MB

    public const STANDARD_SIZES = [
        '300x250', '728x90', '160x600', '300x600', '320x50', '320x100', 'custom'
    ];

    private const ALLOWED_IMAGE_MIMES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    private const BLOCKED_EXTENSIONS = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'bat', 'cmd',
        'sh', 'bash', 'pl', 'py', 'rb', 'jsp', 'asp', 'aspx', 'cgi', 'htaccess', 'svg',
    ];

    private PDO $db;
    private string $storageRoot;

    public function __construct(?PDO $pdo = null, ?string $storageRoot = null) {
        $this->db = $pdo ?? db();
        $this->storageRoot = rtrim($storageRoot ?? (__DIR__ . '/../../uploads/creatives'), '/');
    }

    /**
     * Validate raw file bytes against magic-byte signatures and declared extension.
     * Returns ['ok' => bool, 'mime' => ?string, 'ext' => ?string, 'error' => ?string]
     */
    public static function validateFileContent(string $originalName, string $bytes, string $creativeType = 'banner'): array {
        $size = strlen($bytes);
        if ($size === 0) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Empty file upload'];
        }
        if ($size > self::MAX_UPLOAD_BYTES) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'File exceeds 10 MB limit'];
        }

        // Reject path traversal in filename
        if (str_contains($originalName, '..') || str_contains($originalName, '/') || str_contains($originalName, '\\')) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Invalid filename (path traversal blocked)'];
        }

        // Check all dot-separated extensions (blocks double-extension attacks like banner.php.jpg)
        $parts = explode('.', strtolower($originalName));
        if (count($parts) < 2) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Missing file extension'];
        }
        foreach (array_slice($parts, 1) as $extPart) {
            if (in_array($extPart, self::BLOCKED_EXTENSIONS, true)) {
                return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Executable or disallowed extension blocked: .' . $extPart];
            }
        }

        // Reject embedded PHP tags in uploaded binary/text
        if (stripos($bytes, '<?php') !== false || stripos($bytes, '<?=') !== false) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Executable PHP payload detected and rejected'];
        }

        // Magic-byte signature detection (immune to forged Content-Type headers)
        $detectedMime = self::detectMagicMime($bytes);
        if ($detectedMime === null) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Unrecognized or spoofed file signature'];
        }

        if ($creativeType === 'html5_zip') {
            if ($detectedMime !== 'application/zip') {
                return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'HTML5 creative must be a valid ZIP archive'];
            }
            return ['ok' => true, 'mime' => 'application/zip', 'ext' => 'zip', 'error' => null];
        }

        if (!isset(self::ALLOWED_IMAGE_MIMES[$detectedMime])) {
            return ['ok' => false, 'mime' => null, 'ext' => null, 'error' => 'Unsupported image format: ' . $detectedMime];
        }

        return ['ok' => true, 'mime' => $detectedMime, 'ext' => self::ALLOWED_IMAGE_MIMES[$detectedMime], 'error' => null];
    }

    /**
     * Detect true file MIME strictly from magic bytes.
     */
    public static function detectMagicMime(string $bytes): ?string {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return 'image/png';
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) return 'image/jpeg';
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) return 'image/gif';
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') return 'image/webp';
        if (str_starts_with($bytes, "PK\x03\x04")) return 'application/zip';
        return null;
    }

    /**
     * Inspect an HTML5 ZIP file for Zip Slip, executables, and presence of index.html.
     */
    public static function inspectHtml5Zip(string $zipPath): array {
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'ZipArchive extension unavailable'];
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['ok' => false, 'error' => 'Invalid ZIP archive'];
        }
        $hasIndex = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/') || str_starts_with($name, '\\')) {
                $zip->close();
                return ['ok' => false, 'error' => 'Zip Slip path traversal detected: ' . $name];
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext !== '' && in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
                $zip->close();
                return ['ok' => false, 'error' => 'Disallowed executable file inside ZIP: ' . $name];
            }
            if (strtolower(basename($name)) === 'index.html') {
                $hasIndex = true;
            }
        }
        $zip->close();
        if (!$hasIndex) {
            return ['ok' => false, 'error' => 'HTML5 ZIP must contain an index.html entry point'];
        }
        return ['ok' => true, 'error' => null];
    }

    /**
     * Sanitize HTML content for email swipes and text ads (prevents Stored XSS).
     */
    public static function sanitizeHtml(string $html): string {
        // Strip script, iframe, object, embed, form, style tags and their contents
        $clean = preg_replace('#<(script|iframe|object|embed|form|style)\b[^>]*>.*?</\1>#is', '', $html);
        // Strip remaining dangerous self-closing tags
        $clean = preg_replace('#<(script|iframe|object|embed|link|meta)\b[^>]*\/?>#is', '', (string)$clean);
        // Strip inline event handlers (onclick=, onerror=, onload=, etc.)
        $clean = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string)$clean);
        // Strip javascript: and data: URIs in href/src
        $clean = preg_replace('/(href|src)\s*=\s*(["\']?)\s*(?:javascript|vbscript|data):/i', '$1=$2#blocked:', (string)$clean);
        return trim((string)$clean);
    }

    /**
     * Store a validated creative asset on disk safely and insert DB record.
     */
    public function createCreative(array $meta, ?array $fileInfo = null, int $actorId = 0, string $actorRole = 'admin'): array {
        $offerId = (int)($meta['offer_id'] ?? 0);
        $title   = trim((string)($meta['title'] ?? ''));
        $type    = in_array($meta['creative_type'] ?? '', ['banner','html5_zip','email_swipe','text_ad','landing_asset'], true)
            ? $meta['creative_type'] : 'banner';

        if ($offerId <= 0 || $title === '') {
            return ['ok' => false, 'error' => 'offer_id and title are required'];
        }

        $filePath = null;
        $fileMime = null;
        $fileSize = 0;
        $sha256   = null;

        if ($fileInfo !== null && !empty($fileInfo['bytes'])) {
            $val = self::validateFileContent((string)($fileInfo['name'] ?? 'upload.bin'), (string)$fileInfo['bytes'], $type);
            if (!$val['ok']) {
                return ['ok' => false, 'error' => $val['error']];
            }
            if (!is_dir($this->storageRoot)) {
                @mkdir($this->storageRoot, 0755, true);
            }
            $safeFilename = 'cr_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $val['ext'];
            $destPath = $this->storageRoot . '/' . $safeFilename;
            if (file_put_contents($destPath, $fileInfo['bytes']) === false) {
                return ['ok' => false, 'error' => 'Failed to write creative file'];
            }
            if ($type === 'html5_zip') {
                $zipCheck = self::inspectHtml5Zip($destPath);
                if (!$zipCheck['ok']) {
                    @unlink($destPath);
                    return ['ok' => false, 'error' => $zipCheck['error']];
                }
            }
            $filePath = '/uploads/creatives/' . $safeFilename;
            $fileMime = $val['mime'];
            $fileSize = strlen($fileInfo['bytes']);
            $sha256   = hash('sha256', $fileInfo['bytes']);
        }

        $contentBody  = isset($meta['content_body']) ? self::sanitizeHtml((string)$meta['content_body']) : null;
        $emailSubject = isset($meta['email_subject']) ? trim((string)$meta['email_subject']) : null;
        $formatSize   = trim((string)($meta['format_size'] ?? ''));
        $width        = !empty($meta['width']) ? (int)$meta['width'] : null;
        $height       = !empty($meta['height']) ? (int)$meta['height'] : null;
        if ($formatSize && preg_match('/^(\d+)x(\d+)$/', $formatSize, $m)) {
            $width = (int)$m[1];
            $height = (int)$m[2];
        }

        $stmt = $this->db->prepare(
            "INSERT INTO creatives
             (offer_id, title, creative_type, format_size, width, height, file_path, file_mime, file_size, sha256_hash, content_body, email_subject, geo_targets, device_targets, tags, category, expires_at, status, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'active',?)"
        );
        $stmt->execute([
            $offerId,
            substr($title, 0, 255),
            $type,
            $formatSize ?: null,
            $width,
            $height,
            $filePath,
            $fileMime,
            $fileSize,
            $sha256,
            $contentBody,
            $emailSubject,
            !empty($meta['geo_targets']) ? strtoupper(trim((string)$meta['geo_targets'])) : null,
            !empty($meta['device_targets']) ? strtolower(trim((string)$meta['device_targets'])) : null,
            !empty($meta['tags']) ? trim((string)$meta['tags']) : null,
            !empty($meta['category']) ? trim((string)$meta['category']) : null,
            !empty($meta['expires_at']) ? trim((string)$meta['expires_at']) : null,
            $actorId ?: null,
        ]);
        $id = (int)$this->db->lastInsertId();

        try {
            (new AuditService($this->db))->log($actorId ?: null, $actorRole, 'creative.created', 'creative', (string)$id, null, [
                'offer_id' => $offerId, 'title' => $title, 'type' => $type, 'mime' => $fileMime,
            ], 'Creative uploaded');
        } catch (Throwable $e) {}

        return ['ok' => true, 'id' => $id, 'file_path' => $filePath, 'sha256' => $sha256];
    }

    /**
     * Check whether an affiliate is authorized to access/download a creative.
     */
    public function canAffiliateAccess(int $creativeId, int $affiliateId): bool {
        $s = $this->db->prepare(
            "SELECT cr.id, cr.status, cr.expires_at, o.status AS offer_status, o.visibility, o.id AS offer_id
             FROM creatives cr
             JOIN offers o ON o.id = cr.offer_id
             WHERE cr.id = ? LIMIT 1"
        );
        $s->execute([$creativeId]);
        $row = $s->fetch();
        if (!$row || $row['status'] !== 'active' || $row['offer_status'] !== 'active') return false;
        if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) return false;

        if ($row['visibility'] === 'public') return true;

        // Private offer: affiliate must have an active campaign for this offer
        $c = $this->db->prepare("SELECT id FROM campaigns WHERE offer_id=? AND affiliate_id=? AND status='active' LIMIT 1");
        $c->execute([$row['offer_id'], $affiliateId]);
        return (bool)$c->fetch();
    }

    /**
     * Build safe HTML embed code for an affiliate.
     * HTML5 creatives are isolated in a sandboxed iframe.
     */
    public static function buildEmbedCode(array $creative, string $trackingUrl, string $assetBaseUrl): string {
        $safeTrack = htmlspecialchars($trackingUrl, ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars((string)($creative['title'] ?? 'Promotion'), ENT_QUOTES, 'UTF-8');
        $w = (int)($creative['width'] ?? 300);
        $h = (int)($creative['height'] ?? 250);

        if (($creative['creative_type'] ?? '') === 'html5_zip') {
            $src = htmlspecialchars(rtrim($assetBaseUrl, '/') . (string)($creative['file_path'] ?? ''), ENT_QUOTES, 'UTF-8');
            return sprintf(
                '<iframe src="%s" width="%d" height="%d" frameborder="0" scrolling="no" sandbox="allow-scripts allow-popups allow-top-navigation-by-user-activation" referrerpolicy="no-referrer" title="%s"></iframe>',
                $src, $w, $h, $safeTitle
            );
        }

        if (($creative['creative_type'] ?? '') === 'banner' && !empty($creative['file_path'])) {
            $imgUrl = htmlspecialchars(rtrim($assetBaseUrl, '/') . $creative['file_path'], ENT_QUOTES, 'UTF-8');
            return sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer"><img src="%s" width="%d" height="%d" alt="%s" border="0" /></a>',
                $safeTrack, $imgUrl, $w, $h, $safeTitle
            );
        }

        // Text ad / email swipe
        return sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', $safeTrack, $safeTitle);
    }

    /**
     * Resolve absolute file path safely inside storageRoot (prevents path traversal).
     */
    public function resolveSafeFilePath(string $relativePath): ?string {
        $base = basename($relativePath);
        if ($base === '' || str_contains($base, '..')) return null;
        $candidate = $this->storageRoot . '/' . $base;
        $realRoot = realpath($this->storageRoot);
        $realFile = realpath($candidate);
        if ($realRoot === false || $realFile === false) return null;
        if (!str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)) return null;
        return $realFile;
    }
}
