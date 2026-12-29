<?php

namespace App\Controllers;

use App\Core\Cache;
use App\Core\Controller;
use App\Models\SiteProfile;
use App\Models\Theme;

/**
 * Cacheable generated assets served through the PHP router (everything under
 * /assets is a static Apache alias, so generated CSS lives at /theme.css).
 */
class AssetController extends Controller
{
    /**
     * The site's external theme stylesheet: palette + layout CSS variables for
     * the (default) site preset, followed by the static base rules that were
     * previously inlined into <style> on every page.
     *
     * The URL includes Theme::themeCssVersion() as ?v= so each distinct render
     * is a unique, immutable URL - the browser can cache this for a year and a
     * preset/base change simply mints a new one.
     */
    public function themeCss(): void
    {
        header('Content-Type: text/css; charset=UTF-8');
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Vary: Accept-Encoding');

        echo Theme::cssUser() . "\n" . Theme::cssLayoutUser() . "\n";

        $base = __DIR__ . '/../Core/theme_base.css';
        if (is_file($base)) {
            echo (string) file_get_contents($base);
        }
    }

    /**
     * The member stylesheets, in cascade order. The order IS the stylesheet:
     * the files were loaded one after another before, so concatenating them in
     * this exact sequence cannot change which rule wins.
     */
    private const BUNDLE = [
        'assets/css/utilities.css',
        'assets/css/support.css',
        'assets/css/user.css',
        'assets/css/public.css',
        'assets/css/wall.css',
        'assets/css/chat.css',
    ];

    /**
     * A version that changes whenever any source file does. The layout puts it
     * in the URL, so the immutable cache below is always the right bytes.
     */
    public static function bundleVersion(): string
    {
        $root  = dirname(__DIR__, 2) . '/public/';
        $parts = [];

        foreach (self::BUNDLE as $rel) {
            $file    = $root . $rel;
            $parts[] = $rel . ':' . (is_file($file) ? filemtime($file) . ':' . filesize($file) : '0');
        }

        return substr(sha1(implode('|', $parts)), 0, 12);
    }

    /**
     * One request instead of six, with the comments stripped.
     *
     * The six member stylesheets are 152 KB of source and 25 KB of it is
     * commentary written for whoever maintains them - useful in the repo,
     * useless on the wire. They also cost six round trips per visitor before
     * the browser can paint. This serves the same rules, in the same order,
     * as one immutable document.
     *
     * The sources stay the single source of truth (the smoke suite and every
     * guard read THEM, not this response), and nothing is generated on disk:
     * the bytes are cached in Redis under the version, so a deploy that
     * touches any file simply mints a new one.
     */
    public function bundleCss(): void
    {
        $version = self::bundleVersion();

        header('Content-Type: text/css; charset=UTF-8');
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Vary: Accept-Encoding');
        header('ETag: "' . $version . '"');

        $key = 'css.bundle.' . $version;
        $css = Cache::get($key);
        if ($css === null) {
            $css = self::buildBundle();
            Cache::set($key, $css, 604800);
        }

        echo $css;
    }

    /** Concatenate the six files with their comments removed. */
    private static function buildBundle(): string
    {
        $root = dirname(__DIR__, 2) . '/public/';
        $out  = [];

        foreach (self::BUNDLE as $rel) {
            $file = $root . $rel;
            if (!is_file($file)) {
                continue;
            }
            $css  = (string) file_get_contents($file);
            // No style rule in these files carries a comment marker inside a
            // string, so a plain strip cannot eat a declaration.
            $css  = (string) preg_replace('~/\*.*?\*/~s', '', $css);
            $out[] = '/* ' . basename($rel) . ' */' . "\n" . trim($css);
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * The title image uploaded through the theme editor.
     *
     * It lives in storage/uploads (the one writable directory), which Apache
     * does not alias, so the upload used to be stored at a URL that nothing
     * served: a 404 logo and a watermark that quietly vanished. The router
     * serves the file here instead.
     *
     * Only the generated name shape is accepted - title- <16 hex> . <raster
     * extension> - so this endpoint can never be turned into a reader for
     * the rest of the uploads directory. SVG is deliberately absent: an SVG
     * served from the site's own origin can carry script.
     */
    public function titleImage(string $file): void
    {
        $name = basename($file);

        if ($name === '' || $name !== $file
            || preg_match('/^title-[a-f0-9]{16}\.(?:png|jpe?g|gif|webp)$/i', $name) !== 1) {
            http_response_code(404);
            return;
        }

        $path = dirname(__DIR__, 2) . '/storage/uploads/' . $name;
        if (!is_file($path) || !is_readable($path)) {
            http_response_code(404);
            return;
        }

        // The name is random and the bytes never change under it, so the
        // response is immutable.
        header('Content-Type: ' . mime_for_extension($name));
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');

        readfile($path);
    }

    /**
     * The creator profile's avatar image.
     *
     * Avatars are copied into storage/profile under a random avatar-<hex>
     * name (outside uploads/, so the orphan scanner never touches them) and
     * served here. Only the generated name shape is accepted, so this endpoint
     * can never read another file in storage/.
     */
    public function creatorAvatar(string $file): void
    {
        $name = basename($file);

        if ($name === '' || $name !== $file
            || preg_match(SiteProfile::AVATAR_PATTERN, $name) !== 1) {
            http_response_code(404);
            return;
        }

        $path = SiteProfile::avatarDir() . '/' . $name;
        if (!is_file($path) || !is_readable($path)) {
            http_response_code(404);
            return;
        }

        header('Content-Type: ' . mime_for_extension($name));
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');

        readfile($path);
    }
}