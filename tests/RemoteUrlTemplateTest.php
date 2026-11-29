<?php

declare(strict_types=1);

namespace Cerase\ConnectorSchema\Tests;

use Cerase\ConnectorSchema\Hosts;
use Cerase\ConnectorSchema\Labels;
use Cerase\ConnectorSchema\Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A remote connector's address may be a template whose whole host is one
 * `{KEY}` placeholder naming a credential part declared not secret. The
 * template rules apply whether the connector is published by others or not,
 * and a template remote connector declares only that same field as its host.
 */
final class RemoteUrlTemplateTest extends TestCase
{
    private const ACME_PARTS = [
        ['key' => 'ACME_URL', 'label' => 'Server URL', 'help' => 'The address you open the server at.', 'secret' => false, 'optional' => false],
        ['key' => 'ACME_API_KEY', 'label' => 'API key', 'help' => 'The key you sign in with.', 'secret' => true, 'optional' => false],
        ['key' => 'ACME_PATH', 'label' => 'Path', 'help' => 'The path you open.', 'secret' => false, 'optional' => false],
    ];

    /**
     * @param  list<array<string, mixed>>|null  $parts
     * @return array<string, mixed>
     */
    private static function descriptor(string $url, ?array $parts = null): array
    {
        return [
            'install_remote_url' => $url,
            'credential_parts' => $parts ?? self::ACME_PARTS,
        ];
    }

    private static function label(string $key, string $locale = 'en'): string
    {
        $labels = Labels::for($locale);

        self::assertArrayHasKey($key, $labels, "{$key} is not defined in {$locale}");
        $label = $labels[$key];
        self::assertIsString($label, "{$key} in {$locale}");

        return $label;
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function acceptedRemoteUrls(): iterable
    {
        yield 'a template with a path' => [self::descriptor('{ACME_URL}/mcp')];
        yield 'a template alone' => [self::descriptor('{ACME_URL}')];
        yield 'a template with a slash' => [self::descriptor('{ACME_URL}/')];
        yield 'a template with a deep path' => [self::descriptor('{ACME_URL}/api/v1/mcp')];
        yield 'a template with the adapter path' => [self::descriptor('{ACME_URL}/wp-json/mcp/mcp-adapter-default-server')];
        yield 'a plain public https address' => [self::descriptor('https://mcp.example.com/mcp')];
        yield 'a blank address' => [self::descriptor('')];
        yield 'an absent address' => [['credential_parts' => self::ACME_PARTS]];
        yield 'a null address' => [['install_remote_url' => null, 'credential_parts' => self::ACME_PARTS]];
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    #[DataProvider('acceptedRemoteUrls')]
    public function test_a_usable_remote_address_is_accepted(array $descriptor): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlViolations'), 'Rules::remoteUrlViolations is not defined yet');

        self::assertSame([], Rules::remoteUrlViolations($descriptor, true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidRemoteUrlTemplates(): iterable
    {
        yield 'a scheme before the placeholder' => ['https://{ACME_URL}/mcp'];
        yield 'a placeholder in the path' => ['https://mcp.example.com/{ACME_URL}'];
        yield 'a suffix after the placeholder' => ['{ACME_URL}.example.com/mcp'];
        yield 'a port' => ['{ACME_URL}:8443/mcp'];
        yield 'a user before the host' => ['{ACME_URL}@evil.example.com/mcp'];
        yield 'an at sign in the path' => ['{ACME_URL}/mcp@evil.example.com'];
        yield 'a second placeholder' => ['{ACME_URL}{ACME_PATH}'];
        yield 'a second placeholder in the path' => ['{ACME_URL}/{ACME_PATH}/mcp'];
        yield 'a path starting with two slashes' => ['{ACME_URL}//evil.example.com/mcp'];
        yield 'a query' => ['{ACME_URL}/mcp?x=1'];
        yield 'a fragment' => ['{ACME_URL}/mcp#top'];
        yield 'a backslash' => ['{ACME_URL}\\evil.example.com'];
        yield 'a space in the path' => ['{ACME_URL}/m cp'];
        yield 'a trailing newline' => ["{ACME_URL}/mcp\n"];
        yield 'an opening brace only' => ['{ACME_URL'];
        yield 'a closing brace only' => ['ACME_URL}/mcp'];
        yield 'a key starting with a digit' => ['{1ACME}/mcp'];
        yield 'an empty placeholder' => ['{}'];
        yield 'a leading space' => [' {ACME_URL}/mcp'];
    }

    #[DataProvider('invalidRemoteUrlTemplates')]
    public function test_a_malformed_template_is_refused(string $url): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlViolations'), 'Rules::remoteUrlViolations is not defined yet');

        self::assertSame(
            [self::label('violation.remote_url_template_invalid')],
            Rules::remoteUrlViolations(self::descriptor($url), true),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function templatesNamingNoPlainField(): iterable
    {
        yield 'a secret field' => [self::descriptor('{ACME_API_KEY}/mcp'), 'ACME_API_KEY'];

        yield 'a field not declared' => [self::descriptor('{NOT_DECLARED}/mcp'), 'NOT_DECLARED'];

        yield 'a field without the secret flag' => [self::descriptor('{ACME_URL}/mcp', [
            ['key' => 'ACME_URL', 'label' => 'Server URL', 'help' => 'The address you open the server at.', 'optional' => false],
            ['key' => 'ACME_API_KEY', 'label' => 'API key', 'help' => 'The key you sign in with.', 'secret' => true, 'optional' => false],
        ]), 'ACME_URL'];

        yield 'a provider field declared not secret' => [[
            'install_remote_url' => '{ACME_URL}/mcp',
            'credential_parts' => [],
            'provider_fields' => [
                ['key' => 'ACME_URL', 'label' => 'Server URL', 'help' => 'The address you open the server at.', 'secret' => false, 'optional' => false],
            ],
        ], 'ACME_URL'];

        yield 'no credential parts at all' => [[
            'install_remote_url' => '{ACME_URL}/mcp',
        ], 'ACME_URL'];
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    #[DataProvider('templatesNamingNoPlainField')]
    public function test_a_template_must_name_a_plain_credential_field(array $descriptor, string $field): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlViolations'), 'Rules::remoteUrlViolations is not defined yet');

        $violations = Rules::remoteUrlViolations($descriptor, true);

        self::assertCount(1, $violations);
        self::assertStringContainsString($field, $violations[0]);
        self::assertSame(
            [strtr(self::label('violation.remote_url_field_not_plain'), [':field' => $field])],
            $violations,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPublicPlainUrls(): iterable
    {
        yield 'http' => ['http://mcp.example.com/mcp'];
        yield 'an ip literal' => ['https://10.0.0.5/mcp'];
        yield 'localhost' => ['https://localhost/mcp'];
        yield 'a name with no dot' => ['https://intranet/mcp'];
    }

    #[DataProvider('nonPublicPlainUrls')]
    public function test_a_published_plain_address_must_be_public_https(string $url): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlViolations'), 'Rules::remoteUrlViolations is not defined yet');

        self::assertSame(
            [self::label('install.remote_url.public_message')],
            Rules::remoteUrlViolations(self::descriptor($url), true),
        );
    }

    /**
     * @return iterable<string, array{string, string|null, string|null}>
     */
    public static function unpublishedRemoteUrls(): iterable
    {
        yield 'a private http address' => ['http://10.0.0.5:3000/mcp', null, null];
        yield 'a template' => ['{ACME_URL}/mcp', null, null];
        yield 'a template naming a secret field' => ['{ACME_API_KEY}/mcp', 'violation.remote_url_field_not_plain', 'ACME_API_KEY'];
        yield 'a malformed template' => ['https://{ACME_URL}/mcp', 'violation.remote_url_template_invalid', null];
    }

    #[DataProvider('unpublishedRemoteUrls')]
    public function test_an_unpublished_remote_address_keeps_the_addresses_it_needs(string $url, ?string $labelKey, ?string $field): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlViolations'), 'Rules::remoteUrlViolations is not defined yet');

        $violations = Rules::remoteUrlViolations(self::descriptor($url), false);

        if ($labelKey === null) {
            self::assertSame([], $violations);

            return;
        }

        $expected = self::label($labelKey);
        if ($field !== null) {
            $expected = strtr($expected, [':field' => $field]);
        }

        self::assertSame([$expected], $violations);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function templateKeys(): iterable
    {
        yield 'with a path' => ['{ACME_URL}/mcp', 'ACME_URL'];
        yield 'alone' => ['{ACME_URL}', 'ACME_URL'];
        yield 'a plain url' => ['https://x.example.com/mcp', null];
        yield 'a port' => ['{ACME_URL}:1/mcp', null];
    }

    #[DataProvider('templateKeys')]
    public function test_the_key_of_a_well_formed_template_is_named(string $url, ?string $key): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlTemplateKey'), 'Rules::remoteUrlTemplateKey is not defined yet');

        self::assertSame($key, Rules::remoteUrlTemplateKey($url));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function templateMarkers(): iterable
    {
        yield 'a closing brace' => ['x}', true];
        yield 'an opening brace' => ['{x', true];
        yield 'a plain url' => ['https://mcp.example.com/mcp', false];
    }

    #[DataProvider('templateMarkers')]
    public function test_a_template_is_recognized_by_its_braces(string $url, bool $expected): void
    {
        self::assertTrue(method_exists(Rules::class, 'isRemoteUrlTemplate'), 'Rules::isRemoteUrlTemplate is not defined yet');

        self::assertSame($expected, Rules::isRemoteUrlTemplate($url));
    }

    public function test_a_template_violation_reads_as_a_sentence_in_italian(): void
    {
        self::assertTrue(method_exists(Rules::class, 'remoteUrlViolations'), 'Rules::remoteUrlViolations is not defined yet');

        self::assertSame(
            [self::label('violation.remote_url_template_invalid', 'it')],
            Rules::remoteUrlViolations(self::descriptor('https://{ACME_URL}/mcp'), true, 'it'),
        );

        self::assertSame(
            [strtr(self::label('violation.remote_url_field_not_plain', 'it'), [':field' => 'ACME_API_KEY'])],
            Rules::remoteUrlViolations(self::descriptor('{ACME_API_KEY}/mcp'), true, 'it'),
        );
    }

    public function test_the_new_labels_exist_in_both_locales_and_differ(): void
    {
        $keys = [
            'violation.remote_url_template_invalid',
            'violation.remote_url_field_not_plain',
            'violation.hosts_remote_only_its_field',
            'install.remote_url.public_message',
        ];

        foreach (Labels::LOCALES as $locale) {
            foreach ($keys as $key) {
                $label = self::label($key, $locale);

                self::assertNotSame('', trim($label), "{$key} is empty in {$locale}");
            }

            self::assertStringContainsString(':field', self::label('violation.remote_url_field_not_plain', $locale));
            self::assertStringContainsString(':field', self::label('violation.hosts_remote_only_its_field', $locale));
        }

        foreach ($keys as $key) {
            self::assertNotSame(
                self::label($key, 'en'),
                self::label($key, 'it'),
                "{$key} must have a distinct Italian sentence",
            );
        }
    }

    public function test_the_public_message_mentions_the_template_placeholder(): void
    {
        $english = self::label('install.remote_url.public_message');

        self::assertStringStartsWith('The URL must be https on a public host name', $english);
        self::assertStringContainsString('{FIELD}', $english);
        self::assertStringContainsString('{CAMPO}', self::label('install.remote_url.public_message', 'it'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function remoteTemplateDescriptor(): array
    {
        return [
            'install_mode' => 'remote_url',
            'install_remote_url' => '{ACME_URL}/mcp',
            'credential_parts' => self::ACME_PARTS,
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function hostsOfATemplateConnector(): iterable
    {
        yield 'the template field' => [['hosts' => ['{ACME_URL}']]];
        yield 'the template field with spaces' => [['hosts' => [' {ACME_URL} ']]];
        yield 'null' => [['hosts' => null]];
        yield 'an empty list' => [['hosts' => []]];
    }

    /**
     * @param  array<string, mixed>  $hosts
     */
    #[DataProvider('hostsOfATemplateConnector')]
    public function test_a_template_remote_connector_declares_only_its_own_field(array $hosts): void
    {
        self::assertSame([], Hosts::violations(self::remoteTemplateDescriptor() + $hosts));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function hostsOtherThanTheTemplateField(): iterable
    {
        yield 'a secret field' => [['hosts' => ['{ACME_API_KEY}']]];
        yield 'another plain field' => [['hosts' => ['{ACME_PATH}']]];
        yield 'the field and a host' => [['hosts' => ['{ACME_URL}', 'api.example.com']]];
        yield 'a host name' => [['hosts' => ['api.example.com']]];
        yield 'any host' => [['hosts' => ['*']]];
        yield 'the field twice' => [['hosts' => ['{ACME_URL}', '{ACME_URL}']]];
    }

    /**
     * @param  array<string, mixed>  $hosts
     */
    #[DataProvider('hostsOtherThanTheTemplateField')]
    public function test_other_hosts_on_a_template_remote_connector_are_refused(array $hosts): void
    {
        self::assertSame(
            [strtr(self::label('violation.hosts_remote_only_its_field'), [':field' => 'ACME_URL'])],
            Hosts::violations(self::remoteTemplateDescriptor() + $hosts),
        );
    }

    public function test_a_plain_remote_address_still_declares_no_hosts(): void
    {
        self::assertSame(
            [self::label('violation.hosts_without_runner')],
            Hosts::violations([
                'install_mode' => 'remote_url',
                'install_remote_url' => 'https://mcp.example.com/mcp',
                'hosts' => ['{ACME_URL}'],
                'credential_parts' => self::ACME_PARTS,
            ]),
        );
    }

    public function test_a_template_naming_a_secret_field_refuses_its_hosts(): void
    {
        self::assertSame(
            [strtr(self::label('violation.hosts_remote_only_its_field'), [':field' => 'ACME_API_KEY'])],
            Hosts::violations([
                'install_mode' => 'remote_url',
                'install_remote_url' => '{ACME_API_KEY}/mcp',
                'hosts' => ['{ACME_API_KEY}'],
                'credential_parts' => self::ACME_PARTS,
            ]),
        );
    }

    public function test_a_template_address_decides_the_hosts_with_no_install_mode(): void
    {
        $descriptor = [
            'install_remote_url' => '{ACME_URL}/mcp',
            'credential_parts' => self::ACME_PARTS,
        ];

        self::assertSame([], Hosts::violations($descriptor + ['hosts' => ['{ACME_URL}']]));
        self::assertSame([], Hosts::violations($descriptor + ['hosts' => null]));
        self::assertSame(
            [strtr(self::label('violation.hosts_remote_only_its_field'), [':field' => 'ACME_URL'])],
            Hosts::violations($descriptor + ['hosts' => ['api.example.com']]),
        );
    }

    public function test_refused_hosts_on_a_template_remote_connector_stay_refused(): void
    {
        self::assertSame(
            [self::label('violation.refused_hosts_without_runner')],
            Hosts::violations(self::remoteTemplateDescriptor() + [
                'hosts' => ['{ACME_URL}'],
                'refused_hosts' => ['cdn.example.com'],
            ]),
        );
    }

    public function test_a_runner_connector_keeps_its_field_hosts(): void
    {
        self::assertSame([], Hosts::violations([
            'install_mode' => 'command',
            'install_command' => 'npx -y acme-mcp@1',
            'hosts' => ['{ACME_URL}'],
            'credential_parts' => self::ACME_PARTS,
        ]));
    }
}
