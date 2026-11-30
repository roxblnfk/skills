<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\SkillsSh;

use LLM\Skills\Audit\AuditException;
use LLM\Skills\Discovery\Provider\Source\Http\HttpClient;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;

/**
 * Whether a GitHub repository is public, asked anonymously so a token of the user never
 * makes a private repository look public. Answers are remembered for the run.
 *
 * @internal
 */
final class GithubVisibility
{
    /** @var array<string, bool> */
    private array $known = [];

    public function __construct(
        private readonly HttpClient $http = new StreamHttpClient(),
        private readonly string $apiUrl = 'https://api.github.com',
    ) {}

    /**
     * @param non-empty-string $repository `owner/repo`
     *
     * @throws AuditException when GitHub gives no clear answer
     */
    public function isPublic(string $repository): bool
    {
        if (\array_key_exists($repository, $this->known)) {
            return $this->known[$repository];
        }
        /** @var non-empty-string $url */
        $url = \rtrim($this->apiUrl, '/') . '/repos/' . \implode('/', \array_map('rawurlencode', \explode('/', $repository, 2)));
        try {
            $response = $this->http->get($url, ['Accept' => 'application/vnd.github+json']);
        } catch (HttpException $e) {
            throw new AuditException('GitHub could not be reached: ' . $e->getMessage(), retryable: true, previous: $e);
        }

        if ($response->statusCode === 404) {
            return $this->known[$repository] = false;
        }
        if (!$response->isSuccess()) {
            $retryAfter = $response->header('retry-after');
            throw new AuditException(
                \sprintf('GitHub answered %d for %s', $response->statusCode, $repository),
                retryable: $response->statusCode >= 500 || $response->statusCode === 429 || $response->statusCode === 403,
                retryAfter: $retryAfter !== null && \ctype_digit($retryAfter) ? (int) $retryAfter : null,
            );
        }
        /** @var mixed $data */
        $data = \json_decode($response->body, true);

        return $this->known[$repository] = \is_array($data) && ($data['private'] ?? true) === false;
    }
}
