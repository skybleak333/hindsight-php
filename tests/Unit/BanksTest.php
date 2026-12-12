<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Unit;

use DateTimeImmutable;
use Fedoseev\Hindsight\TagsMatch;
use Fedoseev\Hindsight\Tests\Support\OpenApiContract;
use Psr\Http\Message\RequestInterface;

final class BanksTest extends ClientTestCase
{
    private const PROFILE = [
        'bank_id' => 'support',
        'name' => 'Support agent',
        'disposition' => ['skepticism' => 3, 'literalism' => 3, 'empathy' => 4],
        'mission' => 'Remember customer preferences.',
    ];

    public function test_create_bank_puts_the_profile(): void
    {
        $this->respond('PUT', '/v1/default/banks/support', self::PROFILE);

        $profile = $this->hindsight->createBank('support', name: 'Support agent', reflectMission: 'Remember customer preferences.', options: [
            'disposition_empathy' => 4,
            'enable_observations' => false,
        ]);

        $this->assertSent('PUT', '/v1/default/banks/support');
        $this->assertSame([
            'name' => 'Support agent',
            'reflect_mission' => 'Remember customer preferences.',
            'disposition_empathy' => 4,
            'enable_observations' => false,
        ], $this->http->lastJson());
        $this->assertSame('support', $profile['bank_id']);
    }

    public function test_bank_aliases(): void
    {
        $aliases = ['bank_id' => 'support', 'aliases' => [['alias' => 'helpdesk', 'primary' => true]]];

        $this->respond('POST', '/v1/default/banks/support/aliases', $aliases, 201);
        $this->assertSame($aliases, $this->hindsight->addBankAlias('support', 'helpdesk', primary: true));
        $this->assertSent('POST', '/v1/default/banks/support/aliases');
        $this->assertSame(['alias' => 'helpdesk', 'primary' => true], $this->http->lastJson());

        $this->respond('POST', '/v1/default/banks/support/aliases', $aliases, 201);
        $this->hindsight->addBankAlias('support', 'helpdesk');
        $this->assertSame(['alias' => 'helpdesk'], $this->http->lastJson());

        $this->respond('GET', '/v1/default/banks/support/aliases', $aliases);
        $this->assertSame('helpdesk', $this->hindsight->listBankAliases('support')['aliases'][0]['alias']);
        $this->assertSent('GET', '/v1/default/banks/support/aliases');

        $this->respond('PATCH', '/v1/default/banks/support/aliases/helpdesk', ['bank_id' => 'support', 'aliases' => [['alias' => 'helpdesk', 'primary' => false]]]);
        $this->hindsight->setPrimaryBankAlias('support', 'helpdesk', primary: false);
        $this->assertSent('PATCH', '/v1/default/banks/support/aliases/helpdesk');
        $this->assertSame(['primary' => false], $this->http->lastJson());

        $this->respond('DELETE', '/v1/default/banks/support/aliases/helpdesk', ['bank_id' => 'support', 'aliases' => []]);
        $this->assertSame([], $this->hindsight->removeBankAlias('support', 'helpdesk')['aliases']);
        $this->assertSent('DELETE', '/v1/default/banks/support/aliases/helpdesk');
    }

    public function test_create_bank_with_defaults_sends_an_empty_object(): void
    {
        $this->respond('PUT', '/v1/default/banks/support', self::PROFILE);

        $this->hindsight->createBank('support');

        $this->assertSame('{}', (string) $this->http->lastRequest()->getBody());
    }

    public function test_update_bank_patches_only_given_fields(): void
    {
        $this->respond('PATCH', '/v1/default/banks/support', self::PROFILE);

        $this->hindsight->updateBank('support', reflectMission: 'Remember customer preferences.');

        $this->assertSent('PATCH', '/v1/default/banks/support');
        $this->assertSame(['reflect_mission' => 'Remember customer preferences.'], $this->http->lastJson());
    }

    public function test_list_get_stats_and_delete(): void
    {
        $this->respond('GET', '/v1/default/banks', ['banks' => [['bank_id' => 'support', 'disposition' => self::PROFILE['disposition'], 'matched_aliases' => []]], 'total' => 1, 'limit' => 10, 'offset' => 0]);
        $this->assertSame('support', $this->hindsight->listBanks(search: 'sup', limit: 10)['banks'][0]['bank_id']);
        $this->assertSent('GET', '/v1/default/banks?q=sup&limit=10');

        $this->http->json(['bank_id' => 'support', 'total_nodes' => 10]);
        $this->hindsight->getBankStats('support');
        $this->assertSent('GET', '/v1/default/banks/support/stats');

        $this->respond('DELETE', '/v1/default/banks/support', ['success' => true, 'message' => 'Bank deleted']);
        $this->assertTrue($this->hindsight->deleteBank('support')['success']);
        $this->assertSent('DELETE', '/v1/default/banks/support');
    }

    public function test_stats_summary_between_two_dates(): void
    {
        $this->respond('GET', '/v1/default/banks/support/stats/summary', [
            'bank_id' => 'support', 'start_date' => '2026-12-01T00:00:00+00:00', 'end_date' => '2026-12-08T00:00:00+00:00',
            'documents' => 12, 'entities' => [['name' => 'Alice', 'count' => 7]],
        ]);

        $summary = $this->hindsight->getBankStatsSummary('support', new DateTimeImmutable('2026-12-01 UTC'), '2026-12-08T00:00:00Z');

        $this->assertSame(12, $summary['documents']);
        $this->assertSent('GET', '/v1/default/banks/support/stats/summary?start_date=2026-12-01T00%3A00%3A00%2B00%3A00&end_date=2026-12-08T00%3A00%3A00Z');
    }

    public function test_bank_config(): void
    {
        $config = ['bank_id' => 'support', 'config' => ['retain_chunk_size' => 2000], 'overrides' => ['retain_chunk_size' => 2000]];

        $this->respond('GET', '/v1/default/banks/support/config', $config);
        $this->assertSame(2000, $this->hindsight->getBankConfig('support')['config']['retain_chunk_size']);
        $this->assertSent('GET', '/v1/default/banks/support/config');

        $this->respond('PATCH', '/v1/default/banks/support/config', $config);
        $this->hindsight->updateBankConfig('support', ['retain_chunk_size' => 2000]);
        $this->assertSent('PATCH', '/v1/default/banks/support/config');
        $this->assertSame(['updates' => ['retain_chunk_size' => 2000]], $this->http->lastJson());

        $this->respond('DELETE', '/v1/default/banks/support/config', ['bank_id' => 'support', 'config' => new \stdClass, 'overrides' => new \stdClass]);
        $this->hindsight->resetBankConfig('support');
        $this->assertSent('DELETE', '/v1/default/banks/support/config');
    }

    public function test_each_document_follows_the_cursor(): void
    {
        // The cursor came with 1.3.2, so these requests are checked against that document below.
        $this->checkContract = false;

        $this->http->json(self::documents(['doc-1', 'doc-2'], total: 3, limit: 2, cursor: 'after-2'));
        $this->http->json(self::documents(['doc-3'], total: 3, limit: 2));

        $documents = $this->hindsight->eachDocument('support', tags: ['user:42'], pageSize: 2, query: ['tags_match' => TagsMatch::AllStrict]);

        $this->assertSame([], $this->http->requests, 'Nothing is fetched before the first document is asked for.');
        $this->assertSame(['doc-1', 'doc-2', 'doc-3'], array_column(iterator_to_array($documents), 'id'));
        $this->assertSame([
            '/v1/default/banks/support/documents?tags=user%3A42&limit=2&time_field=created_at&tags_match=all_strict',
            '/v1/default/banks/support/documents?tags=user%3A42&limit=2&cursor=after-2&time_field=created_at&tags_match=all_strict',
        ], $this->requestTargets());

        foreach ($this->http->requests as $request) {
            OpenApiContract::v1_3()->assertRequest($request);
        }
    }

    public function test_each_document_counts_an_offset_on_servers_without_a_cursor(): void
    {
        $this->http->json(self::documents(['doc-1', 'doc-2'], total: 4, limit: 2));
        $this->http->json(self::documents(['doc-3', 'doc-4'], total: 4, limit: 2, offset: 2));

        $this->assertSame(['doc-1', 'doc-2', 'doc-3', 'doc-4'], array_column(iterator_to_array($this->hindsight->eachDocument('support', pageSize: 2)), 'id'));
        $this->assertSame([
            '/v1/default/banks/support/documents?limit=2&time_field=created_at',
            '/v1/default/banks/support/documents?limit=2&offset=2&time_field=created_at',
        ], $this->requestTargets());
    }

    public function test_each_document_does_not_trust_the_total_of_a_capped_search(): void
    {
        $this->http->json(self::documents(['doc-1', 'doc-2'], total: 2, limit: 2) + ['total_is_estimate' => true]);
        $this->http->json(self::documents(['doc-3'], total: 2, limit: 2, offset: 2) + ['total_is_estimate' => true]);

        $this->assertCount(3, iterator_to_array($this->hindsight->eachDocument('support', search: 'invoice', pageSize: 2)));
    }

    public function test_each_document_stops_fetching_when_the_loop_does(): void
    {
        $this->http->json(self::documents(['doc-1', 'doc-2'], total: 4, limit: 2));

        foreach ($this->hindsight->eachDocument('support', pageSize: 2) as $document) {
            $this->assertSame('doc-1', $document['id']);
            break;
        }

        $this->assertCount(1, $this->http->requests);
    }

    public function test_documents(): void
    {
        $this->http->json(['items' => [], 'total' => 0, 'limit' => 50, 'offset' => 0]);
        $this->hindsight->listDocuments('support', search: 'invoice', tags: ['user:42'], limit: 50);
        $this->assertSent('GET', '/v1/default/banks/support/documents?q=invoice&tags=user%3A42&limit=50');

        $this->http->json(['id' => 'doc-1', 'bank_id' => 'support']);
        $this->assertSame('doc-1', $this->hindsight->getDocument('support', 'doc-1')['id']);
        $this->assertSent('GET', '/v1/default/banks/support/documents/doc-1');

        $this->respond('DELETE', '/v1/default/banks/support/documents/doc-1', ['success' => true, 'message' => 'deleted', 'document_id' => 'doc-1', 'memory_units_deleted' => 4]);
        $this->assertSame(4, $this->hindsight->deleteDocument('support', 'doc-1')['memory_units_deleted']);
        $this->assertSent('DELETE', '/v1/default/banks/support/documents/doc-1');
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private static function documents(array $ids, int $total, int $limit, int $offset = 0, ?string $cursor = null): array
    {
        return [
            'items' => array_map(static fn (string $id): array => ['id' => $id], $ids),
            'total' => $total, 'limit' => $limit, 'offset' => $offset,
            ...($cursor === null ? [] : ['next_cursor' => $cursor]),
        ];
    }

    /**
     * @return list<string>
     */
    private function requestTargets(): array
    {
        return array_map(static fn (RequestInterface $request): string => $request->getRequestTarget(), $this->http->requests);
    }
}
