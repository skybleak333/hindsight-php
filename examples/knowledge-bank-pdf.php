<?php

declare(strict_types=1);

use Fedoseev\Hindsight\Exceptions\DocumentDownloadException;
use Fedoseev\Hindsight\Hindsight;

require __DIR__.'/../vendor/autoload.php';

$url = getenv('HINDSIGHT_URL') ?: 'http://127.0.0.1:8888';
$hindsight = new Hindsight($url, apiKey: getenv('HINDSIGHT_API_KEY') ?: null);
$file = __DIR__.'/fixtures/atlas-manual.pdf';
$replace = in_array('--replace', $argv, true);
$expectedHash = hash_file('sha256', $file);
if ($expectedHash === false) {
    throw new RuntimeException('Could not read the example PDF.');
}

$bank = 'php-pdf-example-'.bin2hex(random_bytes(6));
$documentId = 'atlas-manual';
$hindsight->createKnowledgeBank($bank);

$indexAndFind = static function (string $path, string $expectedText) use ($hindsight, $bank, $documentId): array {
    $upload = $hindsight->ingestKnowledgeFiles($bank, [
        ['path' => $path, 'document_id' => $documentId, 'filename' => 'atlas-manual.pdf'],
    ]);
    foreach (array_unique($upload['operation_ids']) as $operationId) {
        $hindsight->waitForKnowledgeBankOperation($bank, $operationId);
    }

    $found = $hindsight->searchKnowledgeBank(
        $bank,
        'How many days do I have to return my Atlas kettle?',
        documentIds: [$documentId],
        options: ['enable_reranking' => false],
    );
    $hit = $found['results'][0] ?? null;
    if (($hit['document_id'] ?? null) !== $documentId || ($hit['page'] ?? null) !== 2
        || ! str_contains($hit['text'] ?? '', $expectedText)) {
        throw new RuntimeException('Expected the '.$expectedText.' return policy on page 2.');
    }

    return $hit;
};

try {
    $hit = $indexAndFind($file, 'fourteen days');
    $copy = tempnam(sys_get_temp_dir(), 'hindsight-pdf-');
    if ($copy === false) {
        throw new RuntimeException('Could not reserve a path for the downloaded PDF.');
    }
    try {
        $hindsight->downloadKnowledgeDocumentToFile($bank, $documentId, $copy, expectedSha256: $expectedHash);
        printf("%s · page %d\n%s\n", $hit['filename'], $hit['page'], trim($hit['text']));
        printf("Original file URL for this temporary bank\n%s%s#page=%d\n", rtrim($url, '/'), $hit['document_url'], $hit['page']);
        printf("Downloaded SHA-256 %s matches the upload.\n", $expectedHash);

        if ($replace) {
            $revision = __DIR__.'/fixtures/atlas-manual-revised.pdf';
            $revisedHash = hash_file('sha256', $revision);
            if ($revisedHash === false || $revisedHash === $expectedHash) {
                throw new RuntimeException('Expected a different PDF for the replacement.');
            }
            $revisedHit = $indexAndFind($revision, 'eighteen days');
            if ($revisedHit['document_url'] !== $hit['document_url']) {
                throw new RuntimeException('Expected the original-file URL to stay the same after replacing the document.');
            }
            printf("\nUpdated rule at the same URL and page\n%s\n", trim($revisedHit['text']));

            try {
                $hindsight->downloadKnowledgeDocumentToFile($bank, $documentId, $copy, expectedSha256: $expectedHash);
                throw new RuntimeException('The replacement unexpectedly matched the old digest.');
            } catch (DocumentDownloadException $error) {
                if (! str_starts_with($error->getMessage(), 'SHA-256 mismatch')) {
                    throw $error;
                }
            }
            if (hash_file('sha256', $copy) !== $expectedHash) {
                throw new RuntimeException('The failed verification changed the saved original.');
            }
            echo "The old digest rejected the replacement and the saved copy was preserved.\n";

            $hindsight->downloadKnowledgeDocumentToFile($bank, $documentId, $copy, expectedSha256: $revisedHash);
            printf("Downloaded SHA-256 %s matches the revised upload.\n", $revisedHash);
        }
    } finally {
        unlink($copy);
    }
} finally {
    $hindsight->deleteKnowledgeBank($bank);
}
