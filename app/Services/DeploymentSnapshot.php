<?php

namespace App\Services;

use App\Models\Deployment;
use Illuminate\Support\Facades\File;

final class DeploymentSnapshot
{
    /** Compare extracted content, never ZIP timestamps or client-supplied counts. */
    public static function capture(string $dir, array $context, ?Deployment $base, ?string $baseDir, ?string $note = null): array
    {
        $changes = ['base_id' => $base?->id];
        if (! $base) {
            $changes['kind'] = 'initial';
            $summary = 'Initial deployment.';
        } elseif ($baseDir === null) {
            $changes['kind'] = 'unavailable';
            $summary = "Build #{$base->id} unavailable for comparison.";
        } else {
            $before = self::files($baseDir);
            $after = self::files($dir);
            $added = count(array_diff_key($after, $before));
            $removed = count(array_diff_key($before, $after));
            $delta = array_diff_assoc($after, $before);
            $modified = count($delta) - $added;
            $groups = [];
            foreach (array_keys($delta + array_diff_key($before, $after)) as $path) {
                $group = match (strtolower(pathinfo((string) $path, PATHINFO_EXTENSION))) {
                    'htm', 'html' => 'HTML',
                    'css' => 'CSS',
                    'js', 'mjs' => 'JS',
                    'jpg', 'jpeg', 'png', 'webp', 'avif', 'svg', 'gif' => 'images',
                    'webm', 'mp4', 'mov', 'mp3', 'wav' => 'media',
                    'woff', 'woff2', 'otf', 'ttf' => 'fonts',
                    default => 'other',
                };
                $groups[$group] = ($groups[$group] ?? 0) + 1;
            }
            $changes += ['kind' => 'diff', 'added' => $added, 'modified' => $modified, 'removed' => $removed, 'groups' => $groups];
            $summary = "Compared with #{$base->id}: ".($added + $modified + $removed === 0
                ? 'No file changes.'
                : "{$added} added, {$modified} modified, {$removed} removed.");
            if ($groups) {
                $summary .= ' '.collect($groups)->map(fn ($count, $type) => "{$type}: {$count}")->implode(', ').'.';
            }
            if ($base->changes !== null) {
                foreach (['description' => 'Description', 'visual_style' => 'Visual style'] as $key => $label) {
                    if ($base->{$key} !== $context[$key]) {
                        $summary .= " {$label} updated.";
                    }
                }
            }
        }

        return [
            'description' => $context['description'],
            'visual_style' => $context['visual_style'],
            'changelog' => filled($note) ? trim($note).' — '.$summary : $summary,
            'changes' => $changes,
        ];
    }

    private static function files(string $dir): array
    {
        $hashes = [];
        foreach (File::allFiles($dir, true) as $file) {
            if (! $file->isLink()) {
                $hashes[$file->getRelativePathname()] = hash_file('sha256', $file->getPathname());
            }
        }

        return $hashes;
    }
}
