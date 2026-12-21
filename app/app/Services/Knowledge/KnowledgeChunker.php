<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeSourceRevision;

class KnowledgeChunker
{
    /**
     * @return array<int, array{ordinal: int, heading_path: array<int, string>, content: string, token_count: int, checksum: string}>
     */
    public function chunk(KnowledgeSourceRevision $revision): array
    {
        $maximum = max(50, (int) config('knowledge-retrieval.max_chunk_tokens', 600));
        $overlap = min($maximum - 1, max(0, (int) config('knowledge-retrieval.overlap_tokens', 60)));
        $definitions = [];

        foreach ($this->sections($revision->content) as $section) {
            foreach ($this->pack($this->blocks($section['content']), $maximum, $overlap) as $content) {
                $content = trim($content);
                if ($content === '') {
                    continue;
                }

                $definitions[] = [
                    'ordinal' => count($definitions) + 1,
                    'heading_path' => $section['heading_path'],
                    'content' => $content,
                    'token_count' => $this->tokenCount($content),
                    'checksum' => hash('sha256', $content),
                ];
            }
        }

        return $definitions;
    }

    public function version(): string
    {
        return (string) config('knowledge-retrieval.chunker_version', '1.0.0');
    }

    public function tokenCount(string $content): int
    {
        preg_match_all('/\p{L}[\p{L}\p{N}_-]*|\p{N}+|[^\s]/u', $content, $matches);

        return count($matches[0]);
    }

    /** @return array<int, array{heading_path: array<int, string>, content: string}> */
    private function sections(string $content): array
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $sections = [];
        $headingPath = [];
        $lines = [];

        $flush = function () use (&$sections, &$headingPath, &$lines): void {
            $body = trim(implode("\n", $lines));
            if ($body !== '') {
                $sections[] = ['heading_path' => [...$headingPath], 'content' => $body];
            }
            $lines = [];
        };

        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^(#{1,6})\s+(.+?)\s*$/u', $line, $matches) === 1) {
                $flush();
                $level = strlen($matches[1]);
                $headingPath = array_slice($headingPath, 0, $level - 1);
                $headingPath[$level - 1] = trim($matches[2]);

                continue;
            }

            $lines[] = rtrim($line);
        }
        $flush();

        return $sections;
    }

    /** @return array<int, string> */
    private function blocks(string $content): array
    {
        $blocks = [];
        $lines = [];
        $insideFence = false;

        $flush = function () use (&$blocks, &$lines): void {
            $block = trim(implode("\n", $lines));
            if ($block !== '') {
                $blocks[] = $block;
            }
            $lines = [];
        };

        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^\s*```/', $line) === 1) {
                $insideFence = ! $insideFence;
                $lines[] = $line;

                continue;
            }

            if (! $insideFence && trim($line) === '') {
                $flush();

                continue;
            }

            $lines[] = $line;
        }
        $flush();

        return $blocks;
    }

    /** @param array<int, string> $blocks
     * @return array<int, string>
     */
    private function pack(array $blocks, int $maximum, int $overlap): array
    {
        $units = [];
        foreach ($blocks as $block) {
            array_push($units, ...$this->splitOversizedBlock($block, $maximum));
        }

        $chunks = [];
        $current = [];
        foreach ($units as $unit) {
            $candidate = implode("\n\n", [...$current, $unit]);
            if ($current !== [] && $this->tokenCount($candidate) > $maximum) {
                $chunks[] = implode("\n\n", $current);
                $current = $this->overlapBlocks($current, $overlap);
                $candidate = implode("\n\n", [...$current, $unit]);
                if ($this->tokenCount($candidate) > $maximum) {
                    $current = [];
                }
            }
            $current[] = $unit;
        }

        if ($current !== []) {
            $chunks[] = implode("\n\n", $current);
        }

        return $chunks;
    }

    /** @return array<int, string> */
    private function splitOversizedBlock(string $block, int $maximum): array
    {
        if ($this->tokenCount($block) <= $maximum) {
            return [$block];
        }

        $fenced = preg_match('/^\s*```([^\n]*)\n(.*)\n```\s*$/su', $block, $matches) === 1;
        $prefix = $fenced ? '```'.trim($matches[1]) : '';
        $suffix = $fenced ? '```' : '';
        $body = $fenced ? $matches[2] : $block;
        $allowance = $fenced ? max(10, $maximum - $this->tokenCount($prefix."\n".$suffix)) : $maximum;
        $parts = $this->hardSplit($body, $allowance);

        if (! $fenced) {
            return $parts;
        }

        return array_map(
            fn (string $part): string => $prefix."\n".$part."\n".$suffix,
            $parts,
        );
    }

    /** @return array<int, string> */
    private function hardSplit(string $content, int $maximum): array
    {
        $words = preg_split('/\s+/u', trim($content)) ?: [];
        $parts = [];
        $current = [];

        foreach ($words as $word) {
            $candidate = implode(' ', [...$current, $word]);
            if ($current !== [] && $this->tokenCount($candidate) > $maximum) {
                $parts[] = implode(' ', $current);
                $current = [];
            }
            $current[] = $word;
        }

        if ($current !== []) {
            $parts[] = implode(' ', $current);
        }

        return $parts;
    }

    /** @param array<int, string> $blocks
     * @return array<int, string>
     */
    private function overlapBlocks(array $blocks, int $maximum): array
    {
        if ($maximum === 0) {
            return [];
        }

        $overlap = [];
        foreach (array_reverse($blocks) as $block) {
            $candidate = [$block, ...$overlap];
            if ($this->tokenCount(implode("\n\n", $candidate)) > $maximum) {
                break;
            }
            $overlap = $candidate;
        }

        return $overlap;
    }
}
