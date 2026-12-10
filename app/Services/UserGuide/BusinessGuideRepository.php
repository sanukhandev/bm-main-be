<?php

namespace App\Services\UserGuide;

use RuntimeException;

final class BusinessGuideRepository
{
    public function all(): array
    {
        $path = resource_path('user-guide/index.json');
        $index = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $pages = is_array($index['pages'] ?? null) ? $index['pages'] : [];

        return array_values(array_filter($pages, static fn (mixed $page): bool => is_array($page)
            && is_string($page['id'] ?? null)
            && is_string($page['title'] ?? null)
            && is_string($page['summary'] ?? null)
            && is_string($page['route'] ?? null)
            && is_array($page['keywords'] ?? null)));
    }

    public function find(string $pageId): ?array
    {
        if (! preg_match('/^[a-z0-9-]+$/D', $pageId)) {
            return null;
        }

        $path = resource_path('user-guide/'.$pageId.'.json');
        if (! is_file($path)) {
            return null;
        }

        $page = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($page)
            || ($page['id'] ?? null) !== $pageId
            || ! is_string($page['title'] ?? null)
            || ! is_string($page['summary'] ?? null)
            || ! is_string($page['route'] ?? null)
            || ! is_array($page['sections'] ?? null)
            || ! is_array($page['fields'] ?? null)) {
            throw new RuntimeException('Business guide page has an invalid structure: '.$pageId);
        }

        return array_intersect_key($page, array_flip([
            'id', 'title', 'summary', 'route', 'sections', 'fields', 'permissions', 'troubleshooting', 'workflow',
        ]));
    }

    public function search(string $query, int $limit = 3): array
    {
        $queryTokens = $this->tokens(mb_substr($query, 0, 120));
        if ($queryTokens === []) {
            return [];
        }

        $ranked = [];
        foreach ($this->all() as $page) {
            if (! is_string($page['id'] ?? null) || ($guide = $this->find($page['id'])) === null) {
                continue;
            }

            $titleMatches = count(array_intersect($queryTokens, $this->tokens((string) ($page['title'] ?? ''))));
            $keywordMatches = count(array_intersect($queryTokens, $this->tokens(implode(' ', (array) ($page['keywords'] ?? [])))));
            $contentMatches = count(array_intersect($queryTokens, $this->tokens(json_encode($guide, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '')));
            $score = ($titleMatches * 5) + ($keywordMatches * 3) + $contentMatches;
            if ($score > 0) {
                $ranked[] = ['score' => $score, 'page' => $guide];
            }
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_column(array_slice($ranked, 0, max(1, min(3, $limit))), 'page');
    }

    private function tokens(string $value): array
    {
        $tokens = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter($tokens ?: [], static fn (string $token): bool => mb_strlen($token) > 1));
    }
}
