<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use Internal\Path;
use LLM\Skills\Filesystem\LinkGuard;

/**
 * Hashes a skill directory so a verdict can be tied to the exact content it was given for.
 *
 * The hash covers every regular file the sync would copy: relative path and content, in
 * byte order of the paths. Links are left out, as the sync never copies them.
 *
 * @internal
 */
final class ContentHasher
{
    /**
     * @return non-empty-string `sha256:` followed by the hex digest
     *
     * @throws AuditException when a file cannot be read
     */
    public function hash(Path $directory): string
    {
        $files = [];
        $this->collect((string) $directory, '', $files);
        \ksort($files, \SORT_STRING);

        $context = \hash_init('sha256');
        foreach ($files as $relative => $absolute) {
            $digest = @\hash_file('sha256', $absolute);
            if ($digest === false) {
                throw new AuditException(\sprintf('cannot read %s', $absolute));
            }
            \hash_update($context, $relative . "\0" . $digest . "\n");
        }

        return 'sha256:' . \hash_final($context);
    }

    /**
     * @param array<string, string> $files relative path => absolute path
     */
    private function collect(string $directory, string $prefix, array &$files): void
    {
        $entries = @\scandir($directory);
        if ($entries === false) {
            throw new AuditException(\sprintf('cannot read %s', $directory));
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . \DIRECTORY_SEPARATOR . $entry;
            if (LinkGuard::isLink($path)) {
                continue;
            }
            if (\is_dir($path)) {
                $this->collect($path, $prefix . $entry . '/', $files);
            } elseif (\is_file($path)) {
                $files[$prefix . $entry] = $path;
            }
        }
    }
}
