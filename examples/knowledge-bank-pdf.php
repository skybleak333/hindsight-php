<?php

declare(strict_types=1);

use Fedoseev\Hindsight\Hindsight;

require __DIR__.'/../vendor/autoload.php';

$url = getenv('HINDSIGHT_URL') ?: 'http://127.0.0.1:8888';
$hindsight = new Hindsight($url, apiKey: getenv('HINDSIGHT_API_KEY') ?: null);
$file = __DIR__.'/fixtures/atlas-manual.pdf';
$expectedHash = hash_file('sha256', $file);
if ($expectedHash === false) {
    throw new RuntimeException('Could not read the example PDF.');
}

$bank = 'php-pdf-example-'.bin2hex(random_bytes(6));
$documentId = 'atlas-manual';
$hindsight->createKnowledgeBank($bank);

try {
    $upload = $hindsight->ingestKnowledgeFiles($bank, [
        ['path' => $file, 'document_id' => $documentId],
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
    if (($hit['page'] ?? null) !== 2 || ! str_contains($hit['text'] ?? '', 'fourteen days')) {
        throw new RuntimeException('Expected the return policy on page 2.');
    }

    $response = $hindsight->downloadKnowledgeDocument($bank, $hit['document_id']);
    $body = $response->getBody();
    $hash = hash_init('sha256');
    try {
        while (! $body->eof()) {
            hash_update($hash, $body->read(8192));
        }
    } finally {
        $body->close();
    }

    $downloadHash = hash_final($hash);
    if ($downloadHash !== $expectedHash) {
        throw new RuntimeException('The downloaded PDF differs from the uploaded file.');
    }

    printf("%s · page %d\n%s\n", $hit['filename'], $hit['page'], trim($hit['text']));
    printf("Original file URL for this temporary bank\n%s%s#page=%d\n", rtrim($url, '/'), $hit['document_url'], $hit['page']);
    printf("Downloaded SHA-256 %s matches the upload.\n", $downloadHash);
} finally {
    $hindsight->deleteKnowledgeBank($bank);
}
