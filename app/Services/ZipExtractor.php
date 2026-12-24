<?php

namespace App\Services;

use App\Exceptions\SiteException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Safely unpacks an uploaded zip of a static site into a directory.
 *
 * Refuses: paths escaping the target (zip slip), absolute paths, symlinks,
 * server-side file types, too many files, too much data (zip bombs), and
 * archives without an index.html. A single wrapping folder ("dist/…") is
 * unwrapped.
 */
class ZipExtractor
{
    /**
     * @return array{file_count: int, size_bytes: int}
     */
    public function extract(string $zipPath, string $targetDir): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new SiteException('The upload is not a valid zip file.');
        }

        try {
            $entries = $this->entries($zip);
            $prefix = $this->wrapperPrefix(array_keys($entries));

            $files = [];
            foreach ($entries as $name => $index) {
                $relative = $prefix === '' ? $name : substr($name, strlen($prefix));
                if ($relative !== '') {
                    $files[$relative] = $index;
                }
            }

            if (! isset($files['index.html'])) {
                throw new SiteException($this->missingIndex(array_keys($entries), $prefix));
            }

            File::ensureDirectoryExists($targetDir);
            $total = 0;
            foreach ($files as $relative => $index) {
                $destination = $targetDir.'/'.$relative;
                File::ensureDirectoryExists(dirname($destination));
                $in = $zip->getStream($zip->getNameIndex($index));
                if ($in === false) {
                    throw new SiteException("Could not read {$relative} from the zip.");
                }
                $out = fopen($destination, 'wb');
                $written = stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                $total += (int) $written;
                if ($total > $this->maxBytes()) {
                    throw new SiteException('The site is larger than the '.config('easyhost.max_upload_mb').' MB limit once unpacked.');
                }
            }

            return ['file_count' => count($files), 'size_bytes' => $total];
        } catch (SiteException $e) {
            File::deleteDirectory($targetDir);
            throw $e;
        } finally {
            $zip->close();
        }
    }

    /**
     * Validated file entries (directories and ignored files left out).
     *
     * @return array<string, int> normalized name => index
     */
    private function entries(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0) {
            throw new SiteException('The zip is empty.');
        }

        $entries = [];
        $declared = 0;
        $blocked = array_map('strtolower', config('easyhost.blocked_extensions', []));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $raw = (string) $stat['name'];
            $name = str_replace('\\', '/', $raw);

            if (str_contains($name, "\0")) {
                throw new SiteException('The zip contains an invalid file name.');
            }
            if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
                throw new SiteException("The zip contains an absolute path: {$raw}");
            }
            $segments = explode('/', $name);
            if (in_array('..', $segments, true)) {
                throw new SiteException("The zip contains a path outside the site: {$raw}");
            }

            // Symlinks: unix mode in the upper 16 bits of the external attributes.
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                if ((($attr >> 16) & 0170000) === 0120000) {
                    throw new SiteException("The zip contains a symbolic link, which isn't allowed: {$raw}");
                }
            }

            if (str_ends_with($name, '/')) {
                continue; // a directory
            }
            if ($this->ignored($name)) {
                continue;
            }

            $name = ltrim(preg_replace('#/+#', '/', preg_replace('#(^|/)\./#', '$1', $name)), '/');
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $basename = strtolower(basename($name));
            if (in_array($extension, $blocked, true) || in_array(ltrim($basename, '.'), $blocked, true)) {
                throw new SiteException("Only static files can be hosted: {$name} isn't allowed.");
            }

            $declared += (int) $stat['size'];
            if ($declared > $this->maxBytes()) {
                throw new SiteException('The site is larger than the '.config('easyhost.max_upload_mb').' MB limit once unpacked.');
            }

            $entries[$name] = $i;
            if (count($entries) > (int) config('easyhost.max_files')) {
                throw new SiteException('The site has more than '.config('easyhost.max_files').' files.');
            }
        }

        if ($entries === []) {
            throw new SiteException('The zip has no files.');
        }

        return $entries;
    }

    /** "dist/" when every file sits in that one folder and there's no root index.html. */
    private function wrapperPrefix(array $names): string
    {
        if (in_array('index.html', $names, true)) {
            return '';
        }
        $first = explode('/', $names[0])[0];
        if ($first === $names[0]) {
            return '';
        }
        foreach ($names as $name) {
            if (! str_starts_with($name, $first.'/')) {
                return '';
            }
        }

        return $first.'/';
    }

    /**
     * Why no index.html was found, naming what to change in the zip.
     *
     * @param  list<string>  $names
     */
    private function missingIndex(array $names, string $prefix): string
    {
        // Names come from the zip: valid UTF-8 (for the JSON answer) and not too long.
        $show = fn (string $name): string => '"'.Str::limit(mb_scrub($name, 'UTF-8'), 80).'"';
        $rule = 'Put index.html at the top of the ZIP, or inside one main folder with nothing next to it.';

        // The index.html closest to the top.
        $indexes = array_values(array_filter($names, fn (string $name): bool => strtolower(basename($name)) === 'index.html'));
        usort($indexes, fn (string $a, string $b): int => substr_count($a, '/') <=> substr_count($b, '/'));
        $index = $indexes[0] ?? null;
        if ($index === null) {
            return "No index.html found in the ZIP. {$rule} For a built project, zip its output folder (dist/ or build/).";
        }

        $folder = dirname($index);
        if ($folder === '.' || $folder.'/' === $prefix) {
            return "Rename {$show($index)} to index.html, in lowercase letters.";
        }
        if (! str_contains($folder, '/')) {
            $outside = array_values(array_filter($names, fn (string $name): bool => ! str_starts_with($name, $folder.'/')));

            return "index.html is in the folder {$show($folder)}, but the ZIP also has {$show($outside[0])} outside it. {$rule}";
        }

        return "index.html is too deep in the ZIP, in {$show($folder)}. Zip that folder itself. {$rule}";
    }

    private function ignored(string $name): bool
    {
        foreach (config('easyhost.ignored_paths', []) as $pattern) {
            if (str_ends_with($pattern, '/')) {
                if (str_starts_with($name, $pattern) || str_contains($name, '/'.$pattern)) {
                    return true;
                }
            } elseif (strcasecmp(basename($name), $pattern) === 0) {
                return true;
            }
        }

        return Str::startsWith(basename($name), '._'); // macOS resource forks
    }

    private function maxBytes(): int
    {
        return (int) config('easyhost.max_upload_mb') * 1024 * 1024;
    }
}
