<?php

declare(strict_types=1);

namespace LLM\Skills\Discovery;

/**
 * Where an installed donor package is published, as far as its metadata tells.
 *
 * @psalm-immutable
 */
final class PackageOrigin
{
    /**
     * @param non-empty-string|null $repository GitHub `owner/repo` of the package source
     * @param bool|null $public `true` when the package came from packagist.org, which serves
     *        public repositories only; `null` when nothing tells
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly ?string $repository,
        public readonly ?bool $public = null,
    ) {}

    /**
     * Reads the origin from a package's source and dist URLs and its notification URL.
     *
     * @param list<string|null> $urls source URL first, then dist URL
     *
     * @psalm-pure
     */
    public static function fromUrls(array $urls, ?string $notificationUrl): self
    {
        $repository = null;
        foreach ($urls as $url) {
            $repository = $url === null ? null : self::githubRepository($url);
            if ($repository !== null) {
                break;
            }
        }
        $public = $notificationUrl !== null && \str_starts_with($notificationUrl, 'https://packagist.org/') ? true : null;

        return new self($repository, $public);
    }

    /**
     * `owner/repo` of a GitHub clone, web or API URL; `null` for any other host.
     *
     * @return non-empty-string|null
     *
     * @psalm-pure
     */
    public static function githubRepository(string $url): ?string
    {
        $patterns = [
            '~^(?:https?|git|ssh)://(?:[^@/]+@)?github\.com/([\w.-]+)/([\w.-]+?)(?:\.git)?/?$~i',
            '~^git@github\.com:([\w.-]+)/([\w.-]+?)(?:\.git)?$~i',
            '~^https://api\.github\.com/repos/([\w.-]+)/([\w.-]+)/(?:zipball|tarball)/~i',
            '~^https://codeload\.github\.com/([\w.-]+)/([\w.-]+)/~i',
        ];
        foreach ($patterns as $pattern) {
            if (\preg_match($pattern, $url, $m) === 1) {
                return $m[1] . '/' . $m[2];
            }
        }

        return null;
    }
}
