<?php

declare(strict_types=1);

namespace Cerase\ConnectorSchema\Tests;

use Cerase\ConnectorSchema\Hosts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hosts a connector's runner is refused on purpose by the egress proxy.
 * A runner declares them after the hosts it reaches, each is a public host
 * name that `hosts` does not already reach, and every defect is reported once
 * in either language.
 */
final class RefusedHostsTest extends TestCase
{
    /**
     * A connector this library's own tests install with a command.
     *
     * @return array<string, mixed>
     */
    private static function command(): array
    {
        return [
            'install_mode' => 'command',
            'install_command' => 'npx -y example-mcp@1',
        ];
    }

    /**
     * A connector this library's own tests install from an image.
     *
     * @return array<string, mixed>
     */
    private static function image(): array
    {
        return [
            'install_mode' => 'image',
            'install_image' => 'ghcr.io/cerase/example:1',
        ];
    }

    private static function withoutRunner(): string
    {
        return 'refused_hosts: a connector reached at its own address runs no runner, so it lists no refused hosts.';
    }

    private static function notAList(): string
    {
        return 'refused_hosts must be a list of host names.';
    }

    private static function invalidHost(string $host): string
    {
        return "refused_hosts › {$host}: write a host name such as cdn.example.com, or *.example.com for any of its subdomains, with no scheme, port or path.";
    }

    private static function platformHost(string $host): string
    {
        return "refused_hosts › {$host}: is not a public host name. A runner reaches the platform's own services through its networks, so the proxy never refuses them.";
    }

    private static function duplicateHost(string $host): string
    {
        return "refused_hosts › {$host}: named twice.";
    }

    private static function reachedHost(string $host): string
    {
        return "refused_hosts › {$host}: is reached through hosts, so the proxy never refuses it. A host refused on purpose is left out of hosts.";
    }

    private static function hostsPlatformHost(string $host): string
    {
        return "hosts › {$host}: is not a public host name. A runner reaches the platform's own services through its networks, never through this list.";
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function acceptedDeclarations(): iterable
    {
        yield 'a command reaching one host and refusing two' => [self::command() + [
            'hosts' => ['app.pagesigner.example'],
            'refused_hosts' => ['cs.metrics.example', 'li.botcheck.example'],
        ]];

        yield 'an image reaching nothing and refusing two' => [self::image() + [
            'hosts' => [],
            'refused_hosts' => ['cs.metrics.example', 'li.botcheck.example'],
        ]];

        yield 'a wider refused wildcard beside a narrower reached host' => [self::command() + [
            'hosts' => ['api.metrics.example'],
            'refused_hosts' => ['*.metrics.example'],
        ]];

        yield 'a bare refused name beside a reached wildcard' => [self::command() + [
            'hosts' => ['*.metrics.example'],
            'refused_hosts' => ['metrics.example'],
        ]];

        yield 'refused names in mixed case' => [self::command() + [
            'hosts' => ['app.pagesigner.example'],
            'refused_hosts' => ['CS.Metrics.Example', 'li.botcheck.example'],
        ]];

        yield 'no refused hosts declared' => [self::command() + [
            'hosts' => [],
            'refused_hosts' => null,
        ]];

        yield 'an empty refused list on a connector reached at its own address' => [[
            'install_mode' => 'remote_url',
            'install_remote_url' => 'https://mcp.example.com/mcp',
            'refused_hosts' => [],
        ]];
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    #[DataProvider('acceptedDeclarations')]
    public function test_an_accepted_declaration_has_no_violation(array $descriptor): void
    {
        self::assertSame([], Hosts::violations($descriptor));
    }

    public function test_a_connector_without_a_runner_cannot_refuse_a_host(): void
    {
        $remote = [
            'install_mode' => 'remote_url',
            'install_remote_url' => 'https://mcp.example.com/mcp',
        ];

        self::assertSame(
            [self::withoutRunner()],
            Hosts::violations($remote + ['refused_hosts' => ['cs.metrics.example']]),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notLists(): iterable
    {
        yield 'a string' => ['cs.metrics.example'];
        yield 'a number' => [3];
        yield 'a map with string keys' => [['a' => 'cs.metrics.example']];
    }

    #[DataProvider('notLists')]
    public function test_refused_hosts_that_are_not_a_list_are_refused(mixed $refused): void
    {
        self::assertSame(
            [self::notAList()],
            Hosts::violations(self::command() + ['hosts' => [], 'refused_hosts' => $refused]),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedEntries(): iterable
    {
        yield 'a bare wildcard' => ['*'];
        yield 'a field reference' => ['{PAGE_URL}'];
        yield 'a scheme' => ['https://cs.metrics.example'];
        yield 'a port' => ['cs.metrics.example:443'];
        yield 'a path' => ['cs.metrics.example/path'];
        yield 'a blank entry' => [''];
        yield 'a number' => [5];
    }

    #[DataProvider('malformedEntries')]
    public function test_a_malformed_refused_host_is_refused(mixed $entry): void
    {
        $shown = is_string($entry) ? $entry : (string) json_encode($entry);

        self::assertSame(
            [self::invalidHost($shown)],
            Hosts::violations(self::command() + ['hosts' => [], 'refused_hosts' => [$entry]]),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function platformNames(): iterable
    {
        yield 'a database' => ['postgres'];
        yield 'the gateway' => ['cerase-gateway'];
    }

    #[DataProvider('platformNames')]
    public function test_a_platform_name_is_refused(string $entry): void
    {
        self::assertSame(
            [self::platformHost($entry)],
            Hosts::violations(self::command() + ['hosts' => [], 'refused_hosts' => [$entry]]),
        );
    }

    public function test_a_refused_host_named_twice_is_refused(): void
    {
        self::assertContains(
            self::duplicateHost('CS.metrics.example'),
            Hosts::violations(self::command() + [
                'hosts' => [],
                'refused_hosts' => ['cs.metrics.example', 'CS.metrics.example'],
            ]),
        );
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function reachedDeclarations(): iterable
    {
        yield 'any host' => [['*'], 'cs.metrics.example'];
        yield 'the same name in another case' => [['cs.metrics.example'], 'CS.Metrics.example'];
        yield 'a subdomain of a reached wildcard' => [['*.metrics.example'], 'cs.metrics.example'];
        yield 'a wildcard under a reached wildcard' => [['*.metrics.example'], '*.cs.metrics.example'];
        yield 'the same wildcard' => [['*.metrics.example'], '*.metrics.example'];
    }

    /**
     * @param  list<string>  $hosts
     */
    #[DataProvider('reachedDeclarations')]
    public function test_a_refused_host_already_reached_through_hosts_is_refused(array $hosts, string $entry): void
    {
        self::assertSame(
            [self::reachedHost($entry)],
            Hosts::violations(self::command() + [
                'hosts' => $hosts,
                'refused_hosts' => [$entry],
            ]),
        );
    }

    public function test_a_refused_host_violation_reads_as_a_sentence_in_italian(): void
    {
        $remote = [
            'install_mode' => 'remote_url',
            'install_remote_url' => 'https://mcp.example.com/mcp',
        ];

        self::assertSame(
            ['refused_hosts: un connettore raggiunto al suo indirizzo non ha un runner, quindi non elenca host rifiutati.'],
            Hosts::violations($remote + ['refused_hosts' => ['cs.metrics.example']], 'it'),
        );

        self::assertSame(
            ["refused_hosts dev'essere una lista di nomi di host."],
            Hosts::violations(self::command() + ['hosts' => [], 'refused_hosts' => 'cs.metrics.example'], 'it'),
        );

        self::assertSame(
            ["refused_hosts › https://cs.metrics.example: scrivi un nome di host come cdn.esempio.it, oppure *.esempio.it per tutti i suoi sottodomini, senza schema, porta o percorso."],
            Hosts::violations(self::command() + ['hosts' => [], 'refused_hosts' => ['https://cs.metrics.example']], 'it'),
        );

        self::assertSame(
            ["refused_hosts › postgres: non è un nome di host pubblico. Un runner raggiunge i servizi della piattaforma attraverso le sue reti, quindi il proxy non li rifiuta mai."],
            Hosts::violations(self::command() + ['hosts' => [], 'refused_hosts' => ['postgres']], 'it'),
        );

        self::assertSame(
            ['refused_hosts › CS.metrics.example: compare due volte.'],
            Hosts::violations(self::command() + [
                'hosts' => [],
                'refused_hosts' => ['cs.metrics.example', 'CS.metrics.example'],
            ], 'it'),
        );

        self::assertSame(
            ['refused_hosts › cs.metrics.example: è raggiunto attraverso hosts, quindi il proxy non lo rifiuta mai. Un host rifiutato apposta resta fuori da hosts.'],
            Hosts::violations(self::command() + [
                'hosts' => ['cs.metrics.example'],
                'refused_hosts' => ['cs.metrics.example'],
            ], 'it'),
        );
    }

    public function test_the_hosts_violations_come_before_the_refused_ones(): void
    {
        self::assertSame(
            [self::hostsPlatformHost('postgres'), self::platformHost('mysql')],
            Hosts::violations(self::command() + [
                'hosts' => ['postgres'],
                'refused_hosts' => ['mysql'],
            ]),
        );
    }

    public function test_every_defect_is_reported_and_none_twice(): void
    {
        $violations = Hosts::violations(self::command() + [
            'hosts' => ['cs.metrics.example'],
            'refused_hosts' => ['*', 'postgres', 'postgres', 'cs.metrics.example'],
        ]);

        self::assertCount(4, $violations);
        self::assertSame(array_values(array_unique($violations)), $violations);
    }
}
