<?php

namespace App\Models;

use App\Core\ImageEditor;
use App\Core\MediaUploader;

/**
 * Creator profile shown on the public /creator page and managed from the admin
 * Creator settings. Persisted as a tiny JSON file (storage/site_profile.json),
 * same pattern as SiteConfig, so it needs no DB migration and survives deploys.
 */
class SiteProfile
{
    public const FILE = '/storage/site_profile.json';

    /** Uploaded avatars live outside uploads/ so the orphan scanner never sees them. */
    public const AVATAR_DIR   = '/storage/profile';
    public const AVATAR_ROUTE = '/creator/avatar/';
    public const AVATAR_PATTERN = '/^avatar-[a-f0-9]{16}\.(?:png|jpe?g|gif|webp)$/i';
    public const MAX_AVATAR_BYTES = 8 * 1024 * 1024;

    private const DEFAULTS = [
        'display_name' => 'Amethyst',
        'tagline'      => '',
        'bio'          => '',
        'avatar'       => '',
        'links'        => [],
    ];

    public static function filePath(): string
    {
        return dirname(__DIR__, 2) . self::FILE;
    }

    public static function avatarDir(): string
    {
        return dirname(__DIR__, 2) . self::AVATAR_DIR;
    }

    public static function all(): array
    {
        $path = self::filePath();
        if (!is_file($path)) {
            return self::DEFAULTS;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data)
            ? array_merge(self::DEFAULTS, $data)
            : self::DEFAULTS;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function save(array $values): void
    {
        $data = array_merge(self::all(), array_intersect_key($values, self::DEFAULTS));

        if (!is_array($data['links'])) {
            $data['links'] = [];
        }

        $data['links'] = array_values(array_filter(
            $data['links'],
            static fn (mixed $link): bool => is_array($link) && !empty($link['label']) && !empty($link['url'])
        ));

        file_put_contents(self::filePath(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /**
     * A URL that is safe to put in an href / src.
     *
     * A URL with a scheme must use one of the allowed schemes (https,
     * mailto); a URL without a scheme is a site-relative path and is kept.
     * javascript:, data:, file: and the protocol-relative //host are
     * refused.
     */
    public static function safeUrl(string $url, array $schemes = ['https', 'mailto']): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        // Protocol-relative: it points at another host.
        if (str_starts_with($url, '//')) {
            return '';
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme === '') {
            return $url;   // a site-relative path
        }
        if (!in_array($scheme, $schemes, true)) {
            return '';
        }
        // https:// needs a host, or it is just a scheme.
        if ($scheme === 'https' && (string) parse_url($url, PHP_URL_HOST) === '') {
            return '';
        }
        return $url;
    }

    /**
     * The name of a stored avatar file when $value is its route path.
     * "/creator/avatar/avatar-<16 hex>.<ext>" -> "avatar-<16 hex>.<ext>".
     */
    public static function storedAvatarName(string $value): ?string
    {
        $value = trim($value);
        // Accept the bare route path (what we store) and a full URL to it.
        $path = (string) (parse_url($value, PHP_URL_PATH) ?? $value);
        $prefix = '#^' . preg_quote(self::AVATAR_ROUTE, '#') . '(avatar-[a-f0-9]{16}\.(?:png|jpe?g|gif|webp))$#i';
        if (preg_match($prefix, $path, $m) === 1) {
            $host = (string) parse_url($value, PHP_URL_HOST);
            if ($host === '' || self::isOwnHost($host)) {
                return $m[1];
            }
        }
        return null;
    }

    /**
     * The public URL to render for the profile avatar, or '' when none is set.
     *
     * Uploaded / copied avatars are served by AssetController@creatorAvatar.
     * External https:// links pass through. Older values (a stored uploads
     * filename, or a link to one of the site's /images/{id} pages) still
     * resolve to the image's public thumbnail so an old profile keeps working
     * until it is saved again.
     */
    public static function avatarUrl(array $profile): string
    {
        $value = trim((string) ($profile['avatar'] ?? ''));
        if ($value === '') {
            return '';
        }

        $name = self::storedAvatarName($value);
        if ($name !== null) {
            return url(self::AVATAR_ROUTE . $name);
        }

        if (preg_match('#^https://#i', $value) === 1) {
            return self::safeUrl($value, ['https']);
        }

        $photoId = self::photoIdFromInput($value);
        if ($photoId !== null) {
            $photo = Photo::find($photoId);
            if ($photo !== null && empty($photo['is_video'])) {
                return public_file_url((string) $photo['filename'], 'thumb');
            }
            return '';
        }

        $filename = self::uploadsFilename($value);
        if ($filename !== null && self::isImageFilename($filename)) {
            return public_file_url($filename, 'thumb');
        }

        return '';
    }

    /**
     * Turn what the admin typed into a stored avatar value.
     *
     *  - an existing generated avatar path is kept as-is
     *  - a link to one of the site's image pages (/images/{id}) or a stored
     *    media filename is COPIED into an avatar file (so non-members see it,
     *    independent of the gallery's membership tier)
     *  - a full external https:// URL is kept as an external image
     *
     * @return array{value:string,error:?string}
     */
    public static function resolveAvatarInput(string $input): array
    {
        $input = trim($input);
        if ($input === '') {
            return ['value' => '', 'error' => null];
        }

        $name = self::storedAvatarName($input);
        if ($name !== null) {
            return ['value' => self::AVATAR_ROUTE . $name, 'error' => null];
        }

        $photoId = self::photoIdFromInput($input);
        if ($photoId !== null) {
            $photo = Photo::find($photoId);
            if ($photo === null) {
                return ['value' => '', 'error' => 'No image was found for that link.'];
            }
            if (!empty($photo['is_video'])) {
                return ['value' => '', 'error' => 'The avatar must be a still image, not a video.'];
            }
            $source = self::imageSourceFor((string) $photo['filename']);
            if ($source === null) {
                return ['value' => '', 'error' => 'That image file could not be read from storage.'];
            }
            $stored = self::storeAvatarFile($source[0], $source[1]);
            return $stored === null
                ? ['value' => '', 'error' => 'The avatar image could not be saved.']
                : ['value' => self::AVATAR_ROUTE . $stored, 'error' => null];
        }

        if (preg_match('#^https://#i', $input) === 1) {
            $safe = self::safeUrl($input, ['https']);
            if ($safe === '') {
                return ['value' => '', 'error' => 'The avatar link must be a valid https:// image URL.'];
            }
            return ['value' => $safe, 'error' => null];
        }

        $filename = self::uploadsFilename($input);
        if ($filename !== null) {
            if (!self::isImageFilename($filename)) {
                return ['value' => '', 'error' => 'The avatar must be an image file.'];
            }
            $source = self::imageSourceFor($filename);
            if ($source === null) {
                return ['value' => '', 'error' => 'That image file could not be read from storage.'];
            }
            $stored = self::storeAvatarFile($source[0], $source[1]);
            return $stored === null
                ? ['value' => '', 'error' => 'The avatar image could not be saved.']
                : ['value' => self::AVATAR_ROUTE . $stored, 'error' => null];
        }

        return ['value' => '', 'error' => 'Enter an avatar image upload, a media filename, a link to one of your site image pages, or a full https:// image URL.'];
    }

    /**
     * Validate and store an uploaded avatar file from $_FILES.
     *
     * @param array<string, mixed> $file
     * @return array{value:string,error:?string}
     */
    public static function storeAvatarUpload(array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return ['value' => '', 'error' => 'The avatar image is too large (max 8 MB).'];
        }
        if ($error !== UPLOAD_ERR_OK) {
            return ['value' => '', 'error' => 'The avatar image could not be uploaded.'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            return ['value' => '', 'error' => 'The avatar image could not be uploaded.'];
        }

        $bytes = (int) ($file['size'] ?? @filesize($tmp));
        if ($bytes <= 0 || $bytes > self::MAX_AVATAR_BYTES) {
            return ['value' => '', 'error' => 'The avatar image is too large (max 8 MB).'];
        }

        // Decide by the bytes, never the uploaded name: SVG (active content
        // served from our own origin) and polyglots never pass getimagesize +
        // image_can_decode.
        $mime = sniff_mime($tmp);
        $ext  = $mime !== '' ? MediaUploader::extensionForMime($mime) : '';
        $info = $ext !== '' ? @getimagesize($tmp) : false;

        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
            || $info === false || $info[0] < 1 || $info[1] < 1
            || $info[0] > 8000 || $info[1] > 8000
            || !image_can_decode($tmp)) {
            return ['value' => '', 'error' => 'The avatar must be a JPG, PNG, GIF or WebP image.'];
        }

        $stored = self::storeAvatarFile($tmp, $ext);
        if ($stored === null) {
            return ['value' => '', 'error' => 'The avatar image could not be saved.'];
        }

        return ['value' => self::AVATAR_ROUTE . $stored, 'error' => null];
    }

    /** Delete a previously generated avatar file (never anything outside storage/profile). */
    public static function deleteStoredAvatar(mixed $value): void
    {
        $name = self::storedAvatarName((string) $value);
        if ($name === null) {
            return;
        }
        $path = self::avatarDir() . '/' . $name;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public static function update(mixed $displayName, mixed $tagline, mixed $bio, mixed $avatar, mixed $links): void
    {
        // The avatar and the links are rendered on the public creator page:
        // an arbitrary URL there is a tracking pixel for every visitor, and
        // an arbitrary scheme is a script injection. Both are filtered here,
        // so no caller can bypass it. A generated avatar path is site-relative
        // and passes through safeUrl() unchanged.
        $safeLinks = [];
        foreach ((array) $links as $link) {
            if (!is_array($link)) {
                continue;
            }
            $label = trim((string) ($link['label'] ?? ''));
            $url   = self::safeUrl((string) ($link['url'] ?? ''));
            if ($label !== '' && $url !== '') {
                $safeLinks[] = ['label' => $label, 'url' => $url];
            }
        }

        self::save([
            'display_name' => trim((string) $displayName),
            'tagline'      => trim((string) $tagline),
            'bio'          => trim((string) $bio),
            'avatar'       => self::safeUrl((string) $avatar, ['https']),
            'links'        => $safeLinks,
        ]);
    }

    /** Any image page id in a site-relative or same-site URL (/images/5709). */
    public static function photoIdFromInput(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $host = (string) parse_url($value, PHP_URL_HOST);
        if ($host !== '' && !self::isOwnHost($host)) {
            return null;
        }

        $path = (string) (parse_url($value, PHP_URL_PATH) ?? '');
        if ($path === '') {
            $path = $value;
        }

        if (preg_match('#(?:^|/)images/(\d+)/?$#', $path, $m) === 1) {
            $id = (int) $m[1];
            return $id > 0 ? $id : null;
        }

        return null;
    }

    /** The bare uploads filename for a filename or uploads/... path, when it exists. */
    public static function uploadsFilename(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('#^(?:https?:)?//#i', $value) === 1) {
            return null;
        }

        $value = str_replace('\\', '/', $value);
        $value = ltrim($value, '/');
        foreach (['storage/uploads/', 'uploads/'] as $prefix) {
            if (stripos($value, $prefix) === 0) {
                $value = substr($value, strlen($prefix));
                break;
            }
        }

        if ($value === '' || strpos($value, '/') !== false || strpos($value, '..') !== false) {
            return null;
        }

        $dir = rtrim((string) config('app.uploads.dir'), '/');
        if ($dir === '' || !@is_file($dir . '/' . $value)) {
            return null;
        }

        return $value;
    }

    private static function isImageFilename(string $filename): bool
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif'], true);
    }

    /**
     * The best local image file for a stored uploads filename: its thumbnail
     * rendition when one exists, otherwise the original.
     *
     * @return array{0:string,1:string}|null [path, extension]
     */
    private static function imageSourceFor(string $filename): ?array
    {
        $dir = rtrim((string) config('app.uploads.dir'), '/');
        if ($dir === '') {
            return null;
        }

        foreach ([$dir . '/thumb_' . $filename, $dir . '/' . $filename] as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            if (@getimagesize($path) === false || !image_can_decode($path)) {
                continue;
            }
            $mime = sniff_mime($path);
            $ext  = $mime !== '' ? MediaUploader::extensionForMime($mime) : strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $ext  = $ext === 'jpeg' ? 'jpg' : strtolower($ext);
            if (in_array($ext, ['jpg', 'png', 'gif', 'webp'], true)) {
                return [$path, $ext];
            }
        }

        return null;
    }

    /** Copy an image into storage/profile under a random avatar name. */
    private static function storeAvatarFile(string $source, string $ext): ?string
    {
        $dir = self::avatarDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        if (!is_writable($dir)) {
            return null;
        }

        $ext  = strtolower($ext) === 'jpeg' ? 'jpg' : strtolower($ext);
        $name = 'avatar-' . bin2hex(random_bytes(8)) . '.' . $ext;
        $dest = $dir . '/' . $name;

        if (!@copy($source, $dest)) {
            return null;
        }
        @chmod($dest, 0664);

        if (class_exists(ImageEditor::class)) {
            @ImageEditor::normalize($dest);
            @ImageEditor::resize($dest, 512);
        }

        return $name;
    }

    private static function isOwnHost(string $host): bool
    {
        $candidates = [env_value('APP_URL')];
        if (!empty($_SERVER['HTTP_HOST'])) {
            $candidates[] = (string) $_SERVER['HTTP_HOST'];
        }

        $host = preg_replace('/^www\./i', '', strtolower(trim($host)));
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '') {
                continue;
            }
            $withScheme = strpos($candidate, '://') === false ? 'https://' . $candidate : $candidate;
            $own = strtolower((string) (parse_url($withScheme, PHP_URL_HOST) ?? ''));
            $own = preg_replace('/^www\./i', '', $own);
            if ($own !== '' && $own === $host) {
                return true;
            }
        }

        return false;
    }
}
