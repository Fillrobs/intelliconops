<?php

namespace Tests\Unit;

use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\KnowledgeChunker;
use Tests\TestCase;

class KnowledgeChunkerTest extends TestCase
{
    public function test_chunking_is_deterministic_bounded_and_heading_aware(): void
    {
        config()->set('knowledge-retrieval.max_chunk_tokens', 50);
        config()->set('knowledge-retrieval.overlap_tokens', 5);
        $content = <<<'MARKDOWN'
# Network policy

Public SSH ingress is forbidden. Use the private operations network and retain approval evidence.

## Verification

Verify the saved plan, health check, audit record, source revision, and checksum before continuing. Repeat these controls for every environment and provider.

```bash
tofu plan -out saved.plan
sha256sum saved.plan
```
MARKDOWN;
        $revision = new KnowledgeSourceRevision(['content' => $content]);
        $chunker = app(KnowledgeChunker::class);

        $first = $chunker->chunk($revision);
        $second = $chunker->chunk($revision);

        $this->assertSame($first, $second);
        $this->assertNotEmpty($first);
        $this->assertSame(['Network policy'], $first[0]['heading_path']);
        $this->assertContains(['Network policy', 'Verification'], array_column($first, 'heading_path'));
        foreach ($first as $index => $chunk) {
            $this->assertSame($index + 1, $chunk['ordinal']);
            $this->assertLessThanOrEqual(50, $chunk['token_count']);
            $this->assertSame(hash('sha256', $chunk['content']), $chunk['checksum']);
        }
        $this->assertStringContainsString('```bash', implode("\n", array_column($first, 'content')));
    }
}
