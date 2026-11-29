<?php

declare(strict_types=1);

namespace Cerase\ConnectorSchema;

use Closure;

/**
 * Format rules for the connector install descriptor — the security boundary of
 * the whole schema.
 *
 * `COMMAND_REGEX` guards the stdio install command: it is served to the
 * sandboxed runner, so no quoting, pipes, redirection, substitution or
 * chaining may pass. `IMAGE_REGEX` guards the OCI image reference so nothing
 * can break out of the docker argument. Both literals are byte-identical to
 * the ones the marketplace publisher form enforces; they live here so the two
 * apps share ONE pattern instead of two copies that can drift.
 */
final class Rules
{
    /**
     * Install command: letters, digits, spaces and - _ . / : @ % + only.
     */
    public const COMMAND_REGEX = '~^[A-Za-z0-9 \-_./:@%+]+$~';

    /**
     * OCI image reference: letters, digits and . _ / : @ - + only (no spaces).
     */
    public const IMAGE_REGEX = '~^[A-Za-z0-9._/:@\-+]+$~';

    /**
     * Every auth kind a connector may declare, in the order the form offers
     * them. A kind is declared here before any consumer can connect it, so a
     * publisher can describe the login its connector needs.
     */
    public const AUTH_KINDS = ['none', 'bearer', 'oauth2', 'browser'];

    /**
     * The auth kinds a consumer can connect today. A kind moves here only when
     * the consumers can serve it, by a release of this library — until then a
     * connector that needs it is refused rather than installed unusable.
     */
    public const AUTH_KINDS_SERVED = ['none', 'bearer', 'oauth2', 'browser'];

    /**
     * The schemes that wrap a header-delivered key: `bearer` sends
     * `Bearer <key>`, `bare` sends `<key>`, `basic` sends
     * `Basic base64(<user>:<key>)`.
     */
    public const HEADER_SCHEMES = ['bearer', 'bare', 'basic'];

    /** The header a key is sent in when the block names none. */
    public const HEADER_DEFAULT_NAME = 'Authorization';

    /** The keys an `auth_header` block may carry. */
    public const HEADER_KEYS = ['name', 'scheme', 'basic_user', 'extra'];

    /**
     * A header name: an RFC 9110 token. Anchored with \A and \z, never $,
     * because $ also matches before a trailing newline and would let a name
     * split a header.
     */
    public const HEADER_NAME_REGEX = '~\A[!#$%&\'*+\-.^_`|\~0-9A-Za-z]+\z~';

    /**
     * The headers the HTTP client and the MCP transport set on every request to
     * a connector: framing and connection, content negotiation, MCP's session
     * and protocol version. A block naming one would replace what the transport
     * decided.
     */
    public const HEADERS_SET_BY_TRANSPORT = ['Host', 'Content-Length', 'Transfer-Encoding', 'Connection', 'Keep-Alive', 'Upgrade', 'TE', 'Trailer', 'Expect', 'Proxy-Authorization', 'Proxy-Connection', 'Accept', 'Accept-Encoding', 'Content-Type', 'User-Agent', 'Mcp-Session-Id', 'MCP-Protocol-Version', 'Last-Event-ID'];

    /**
     * Headers with this prefix are the platform's own, such as the runner
     * token.
     */
    public const PLATFORM_HEADER_PREFIX = 'X-Cerase-';

    /**
     * Cross-field violation: `credential_delivery` is `env` but no
     * `credential_env` (the env-var NAME) was given — the per-connection runner
     * is spawned fail-closed and can never receive its credential.
     */
    public const VIOLATION_CREDENTIAL_ENV_REQUIRED = 'credential_env_required';

    /**
     * Cross-field violation: `auth_kind` is `oauth2` but no `auth_provider` slug
     * was given — an OAuth connector with no provider cannot resolve its OAuth
     * app / discovery, so it can never complete a connection.
     */
    public const VIOLATION_AUTH_PROVIDER_REQUIRED = 'auth_provider_required';

    /**
     * Cross-field violation: `auth_kind` is a kind the schema declares but no
     * consumer can connect yet, so the connector would be installed with no way
     * to link an account.
     */
    public const VIOLATION_AUTH_KIND_NOT_SERVED = 'auth_kind_not_served';

    /**
     * A connector authenticating with a key declares no `credential_parts`, so
     * the field the person types has nowhere to say where its value is found.
     */
    public const VIOLATION_CREDENTIAL_FIELDS_REQUIRED = 'credential_fields_required';

    /** A field's key is blank or is not a valid variable name. */
    public const VIOLATION_FIELD_KEY_INVALID = 'field_key_invalid';

    /** Two fields of one list share a key. */
    public const VIOLATION_FIELD_KEY_DUPLICATE = 'field_key_duplicate';

    /** A field has no label. */
    public const VIOLATION_FIELD_LABEL_REQUIRED = 'field_label_required';

    /** A field has no sentence saying where its value is found. */
    public const VIOLATION_FIELD_HELP_REQUIRED = 'field_help_required';

    /** `secret` or `optional` is not a boolean. */
    public const VIOLATION_FIELD_FLAG_INVALID = 'field_flag_invalid';

    /** A field's `suggest` is malformed; the detail says how. */
    public const VIOLATION_FIELD_SUGGESTION_INVALID = 'field_suggestion_invalid';

    /** A field of `provider_fields` declares a suggestion, which only an account's field may. */
    public const VIOLATION_FIELD_SUGGESTION_NOT_ALLOWED = 'field_suggestion_not_allowed';

    /**
     * The Laravel validation rule string for the install command.
     */
    public static function commandRule(): string
    {
        return 'regex:'.self::COMMAND_REGEX;
    }

    /**
     * The Laravel validation rule string for the install image reference.
     */
    public static function imageRule(): string
    {
        return 'regex:'.self::IMAGE_REGEX;
    }

    /**
     * Whether the given string is an acceptable install command.
     */
    public static function commandIsValid(string $command): bool
    {
        return preg_match(self::COMMAND_REGEX, $command) === 1;
    }

    /**
     * Whether the given string is an acceptable OCI image reference.
     */
    public static function imageIsValid(string $image): bool
    {
        return preg_match(self::IMAGE_REGEX, $image) === 1;
    }

    /**
     * Whether the image reference is pinned by digest: a valid OCI reference
     * ending in `@sha256:` followed by 64 lowercase hex characters. A tag can
     * be moved to another image; a digest cannot.
     */
    public static function isPinnedImage(string $image): bool
    {
        return self::imageIsValid($image)
            && preg_match('~@sha256:[a-f0-9]{64}\z~', $image) === 1;
    }

    /**
     * Whether the URL is https on a public host name: the address a connector
     * published by others is reached at.
     *
     * An administrator's own connector may sit on a private address inside
     * their network, so the box allows one. A published connector's URL is
     * typed by its publisher, and the box calls it from inside the customer's
     * network, so a private address would let a publisher reach that network.
     * This rule refuses an IP literal, a host with no dot and localhost with
     * every name under it; a public name resolving to a private address is the
     * box's to refuse when it calls.
     */
    public static function isPublicHttpsUrl(string $url): bool
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        // parse_url keeps the brackets around an IPv6 literal; filter_var
        // needs the bare address.
        $address = trim($host, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        $host = strtolower(rtrim($host, '.'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }

        return str_contains($host, '.');
    }

    /**
     * Whether the remote address is a template: it holds a `{` or a `}`.
     *
     * A template lets whoever connects supply the server's own address, so its
     * whole host is one `{KEY}` placeholder naming a credential part declared
     * `secret: false`.
     */
    public static function isRemoteUrlTemplate(string $url): bool
    {
        return str_contains($url, '{') || str_contains($url, '}');
    }

    /**
     * The KEY of a well-formed remote address template, or null.
     *
     * Well-formed means the whole host is one `{KEY}` placeholder followed only
     * by a path. A scheme or host before it, a port, an `@`, a query, a
     * fragment or a second placeholder is refused. Anchored with \A and \z,
     * never $, so a trailing newline is refused.
     */
    public static function remoteUrlTemplateKey(string $url): ?string
    {
        if (preg_match('~\A\{([A-Za-z_][A-Za-z0-9_]*)\}(?:/(?!/)[A-Za-z0-9\-._\~%!$&\'()*+,;=:/]*)?\z~', $url, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Every reason a remote address cannot be used, one sentence each, in
     * English or Italian. An empty list means the address is usable.
     *
     * A template is held to the same rule whether the connector is published by
     * others or not: its whole host is one `{KEY}` placeholder naming a
     * `credential_parts` field declared `secret: false`, followed only by a
     * path. A plain address of a connector published by others must be https on
     * a public host name. An absent, null or blank address declares nothing.
     *
     * @param  array<string, mixed>  $descriptor
     * @return list<string>
     */
    public static function remoteUrlViolations(array $descriptor, bool $publishedByOthers, string $locale = 'en'): array
    {
        $url = $descriptor['install_remote_url'] ?? null;
        if (! is_string($url) || trim($url) === '') {
            return [];
        }

        $labels = Labels::for($locale);
        $message = static function (string $key, array $replace = []) use ($labels): string {
            $template = $labels[$key] ?? $key;

            return strtr((string) $template, $replace);
        };

        if (self::isRemoteUrlTemplate($url)) {
            $key = self::remoteUrlTemplateKey($url);
            if ($key === null) {
                return [$message('violation.remote_url_template_invalid')];
            }
            if (! self::isPlainCredentialPart($descriptor, $key)) {
                return [$message('violation.remote_url_field_not_plain', [':field' => $key])];
            }

            return [];
        }

        if ($publishedByOthers && ! self::isPublicHttpsUrl($url)) {
            return [$message('install.remote_url.public_message')];
        }

        return [];
    }

    /**
     * The cross-field descriptor rules, as a PURE function.
     *
     * The first two are the SAME rules the Filament forms enforce via
     * `->required()` when {@see ConnectorSchemaConfig::strictCrossField()} is
     * on. The third is always refused: a declared kind no consumer can connect
     * yet would install a connector with no way to link an account. Exposing
     * them here lets the SERVER side (the control-plane's custom-connector
     * registrar / API-maintainer path) reject the identical set — one
     * definition, so the form and the API can never drift.
     *
     * Returns the violated rule codes (an empty list = the descriptor is
     * well-formed against the rules). A blank string counts as missing:
     *
     *   - {@see VIOLATION_CREDENTIAL_ENV_REQUIRED}: `credential_delivery` is
     *     `env` but `credential_env` is blank;
     *   - {@see VIOLATION_AUTH_PROVIDER_REQUIRED}: `auth_kind` is `oauth2` but
     *     `auth_provider` is blank;
     *   - {@see VIOLATION_AUTH_KIND_NOT_SERVED}: `auth_kind` is a declared kind
     *     no consumer can connect yet.
     *
     * The served kinds default to {@see AUTH_KINDS_SERVED}; a caller may pass
     * a synthetic list to exercise the not-served branch.
     *
     * @param  array<string, mixed>  $descriptor
     * @param  list<string>  $served
     * @return list<string>
     */
    public static function crossFieldViolations(array $descriptor, array $served = self::AUTH_KINDS_SERVED): array
    {
        $violations = [];

        if (($descriptor['credential_delivery'] ?? null) === 'env'
            && self::isBlank($descriptor['credential_env'] ?? null)) {
            $violations[] = self::VIOLATION_CREDENTIAL_ENV_REQUIRED;
        }

        if (($descriptor['auth_kind'] ?? null) === 'oauth2'
            && self::isBlank($descriptor['auth_provider'] ?? null)) {
            $violations[] = self::VIOLATION_AUTH_PROVIDER_REQUIRED;
        }

        $kind = $descriptor['auth_kind'] ?? null;
        if (is_string($kind)
            && in_array($kind, self::AUTH_KINDS, true)
            && ! in_array($kind, $served, true)) {
            $violations[] = self::VIOLATION_AUTH_KIND_NOT_SERVED;
        }

        return $violations;
    }

    /**
     * One cross-field violation code as a sentence, in English or Italian.
     * Falls back to the code when the catalog has no label for it.
     */
    public static function crossFieldViolationMessage(string $code, string $locale = 'en'): string
    {
        $message = Labels::for($locale)['violation.'.$code] ?? null;

        return is_string($message) ? $message : $code;
    }

    /**
     * The Laravel validation closure that refuses an auth kind no consumer can
     * connect yet, with the same sentence the server-side callers use.
     *
     * The served kinds default to {@see AUTH_KINDS_SERVED}; a caller may pass
     * a synthetic list to exercise the not-served branch.
     *
     * @param  list<string>  $served
     */
    public static function authKindRule(string $locale = 'en', array $served = self::AUTH_KINDS_SERVED): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($locale, $served): void {
            if (is_string($value)
                && in_array($value, self::AUTH_KINDS, true)
                && ! in_array($value, $served, true)) {
                $fail(self::crossFieldViolationMessage(self::VIOLATION_AUTH_KIND_NOT_SERVED, $locale));
            }
        };
    }

    /**
     * The rules every declared field obeys, as a PURE function.
     *
     * Every field of `credential_parts` and `provider_fields` has a key, a
     * label and one sentence (`help`) saying where its value is found in the
     * product the connector talks to; a connector that authenticates with a key
     * declares the field the person types; a suggestion names only fields of
     * the same list that are not secret. See {@see CredentialFields}.
     *
     * Each violation names the list and the field key it is about, and carries
     * a detail for the suggestion rule; {@see fieldViolationMessage()} turns
     * one into a sentence. An empty list means the fields are well declared.
     *
     * @param  array<string, mixed>  $descriptor  needs `auth_kind`, `credential_parts`, `provider_fields`
     * @return list<array{code: string, list: string, key: string, detail: string}>
     */
    public static function fieldViolations(array $descriptor): array
    {
        $violations = [];
        $add = static function (string $code, string $list, string $key, string $detail = '') use (&$violations): void {
            $violations[] = ['code' => $code, 'list' => $list, 'key' => $key, 'detail' => $detail];
        };

        $parts = $descriptor['credential_parts'] ?? null;
        if (($descriptor['auth_kind'] ?? null) === 'bearer' && (! is_array($parts) || $parts === [])) {
            $add(self::VIOLATION_CREDENTIAL_FIELDS_REQUIRED, 'credential_parts', '');
        }

        foreach (CredentialFields::LISTS as $list) {
            $fields = $descriptor[$list] ?? null;
            if (! is_array($fields) || $fields === []) {
                continue;
            }
            $fields = array_values($fields);

            // What a suggestion may name: the other fields of this list that
            // are declared not secret.
            $plain = [];
            foreach ($fields as $field) {
                if (is_array($field) && ($field['secret'] ?? true) === false) {
                    $plain[trim((string) ($field['key'] ?? ''))] = true;
                }
            }

            $seen = [];
            foreach ($fields as $i => $field) {
                if (! is_array($field)) {
                    $add(self::VIOLATION_FIELD_KEY_INVALID, $list, '#'.($i + 1));

                    continue;
                }
                $key = trim((string) ($field['key'] ?? ''));
                $name = $key !== '' ? $key : '#'.($i + 1);
                if (preg_match(CredentialFields::KEY_REGEX, $key) !== 1) {
                    $add(self::VIOLATION_FIELD_KEY_INVALID, $list, $name);
                } elseif (isset($seen[$key])) {
                    $add(self::VIOLATION_FIELD_KEY_DUPLICATE, $list, $name);
                }
                $seen[$key] = true;
                if (self::isBlank($field['label'] ?? null)) {
                    $add(self::VIOLATION_FIELD_LABEL_REQUIRED, $list, $name);
                }
                if (self::isBlank($field['help'] ?? null)) {
                    $add(self::VIOLATION_FIELD_HELP_REQUIRED, $list, $name);
                }
                foreach (['secret', 'optional'] as $flag) {
                    if (array_key_exists($flag, $field) && ! is_bool($field[$flag])) {
                        $add(self::VIOLATION_FIELD_FLAG_INVALID, $list, $name, $flag);
                    }
                }

                if (! array_key_exists('suggest', $field) || $field['suggest'] === null) {
                    continue;
                }
                if ($list !== 'credential_parts') {
                    $add(self::VIOLATION_FIELD_SUGGESTION_NOT_ALLOWED, $list, $name);

                    continue;
                }
                $problem = self::suggestionProblem($field['suggest'], $key, $plain);
                if ($problem !== null) {
                    $add(self::VIOLATION_FIELD_SUGGESTION_INVALID, $list, $name, $problem);
                }
            }
        }

        return $violations;
    }

    /**
     * One violation from {@see fieldViolations()} as a sentence, in English or
     * Italian.
     *
     * @param  array{code: string, list: string, key: string, detail: string}  $violation
     */
    public static function fieldViolationMessage(array $violation, string $locale = 'en'): string
    {
        $labels = Labels::for($locale);
        $template = $labels['violation.'.$violation['code']] ?? $violation['code'];

        return strtr((string) $template, [
            ':list' => $violation['list'],
            ':key' => $violation['key'],
            ':detail' => $violation['detail'],
        ]);
    }

    /**
     * Whether a connector's `auth_header` block may not name this header: the
     * transport sets it on every request, or it belongs to the platform.
     */
    public static function isReservedHeader(string $name): bool
    {
        foreach (self::HEADERS_SET_BY_TRANSPORT as $reserved) {
            if (strcasecmp($name, $reserved) === 0) {
                return true;
            }
        }

        return stripos($name, self::PLATFORM_HEADER_PREFIX) === 0;
    }

    /**
     * Every reason a header-delivery connector's `auth_header` block cannot be
     * read, one sentence each, in English or Italian.
     *
     * The block says how the key travels in the header: its name, the scheme
     * that wraps it, the field holding a basic user, and any fixed extra
     * headers built from the connector's fields. Only a connector whose
     * delivery is `header` (the default when none is declared) declares one;
     * a missing block declares nothing. An empty list means the block is valid.
     *
     * @param  array<string, mixed>  $descriptor
     * @return list<string>
     */
    public static function headerViolations(array $descriptor, string $locale = 'en'): array
    {
        $labels = Labels::for($locale);
        $message = static function (string $code, array $replace = []) use ($labels): string {
            $template = $labels['violation.'.$code] ?? $code;

            return strtr((string) $template, $replace);
        };

        $block = $descriptor['auth_header'] ?? null;
        if ($block === null) {
            return [];
        }

        $delivery = $descriptor['credential_delivery'] ?? null;
        if ($delivery !== null && $delivery !== 'header') {
            return [$message('header_only_with_header_delivery')];
        }

        if (! is_array($block) || ($block !== [] && array_is_list($block))) {
            return [$message('header_not_a_mapping')];
        }

        $found = [];

        foreach (array_keys($block) as $key) {
            if (! in_array($key, self::HEADER_KEYS, true)) {
                $found[] = $message('header_key_unknown', [':key' => self::shown($key)]);
            }
        }

        $mainName = self::HEADER_DEFAULT_NAME;
        if (array_key_exists('name', $block)) {
            $name = $block['name'];
            if (is_string($name) && preg_match(self::HEADER_NAME_REGEX, $name) === 1) {
                $mainName = $name;
                $reserved = self::reservedHeaderMessage($name, $message);
                if ($reserved !== null) {
                    $found[] = $reserved;
                }
            } else {
                $found[] = $message('header_name_invalid', [':name' => self::shown($name)]);
            }
        }

        $scheme = $block['scheme'] ?? null;
        if (array_key_exists('scheme', $block)
            && (! is_string($scheme) || ! in_array($scheme, self::HEADER_SCHEMES, true))) {
            $found[] = $message('header_scheme_unknown', [':scheme' => self::shown($scheme)]);
        }
        $effectiveScheme = is_string($scheme) ? $scheme : 'bearer';

        $parts = self::partKeys($descriptor);
        $basicUser = $block['basic_user'] ?? null;
        if ($effectiveScheme === 'basic') {
            if (! is_string($basicUser) || trim($basicUser) === '') {
                $found[] = $message('header_basic_user_required');
            } elseif (! isset($parts[trim($basicUser)])) {
                $found[] = $message('header_basic_user_unknown', [':field' => $basicUser]);
            }
        } elseif (array_key_exists('basic_user', $block)) {
            $found[] = $message('header_basic_user_only_with_basic');
        }

        if (array_key_exists('extra', $block)) {
            $extra = $block['extra'];
            if (! is_array($extra) || ($extra !== [] && array_is_list($extra))) {
                $found[] = $message('header_extra_not_a_mapping');
            } else {
                foreach ($extra as $header => $value) {
                    $header = (string) $header;

                    if (preg_match(self::HEADER_NAME_REGEX, $header) !== 1) {
                        $found[] = $message('header_name_invalid', [':name' => $header]);
                    } elseif (strcasecmp($header, $mainName) === 0) {
                        $found[] = $message('header_extra_name_already_sent', [':name' => $header]);
                    } else {
                        $reserved = self::reservedHeaderMessage($header, $message);
                        if ($reserved !== null) {
                            $found[] = $reserved;
                        }
                    }

                    // A value is one line of text: a control character other
                    // than a tab, or DEL, could split the header.
                    if (! is_string($value) || preg_match('~[\x00-\x08\x0A-\x1F\x7F]~', $value) === 1) {
                        $found[] = $message('header_extra_value_invalid', [':name' => $header]);

                        continue;
                    }

                    preg_match_all(CredentialFields::PLACEHOLDER_REGEX, $value, $matches);
                    foreach ($matches[1] as $field) {
                        if (! isset($parts[$field])) {
                            $found[] = $message('header_extra_field_unknown', [
                                ':name' => $header,
                                ':field' => $field,
                            ]);
                        }
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The sentence for a header the transport or the platform sets, or null
     * when the name is free.
     */
    private static function reservedHeaderMessage(string $name, Closure $message): ?string
    {
        if (stripos($name, self::PLATFORM_HEADER_PREFIX) === 0) {
            return $message('header_platform_reserved', [':name' => $name]);
        }

        return self::isReservedHeader($name)
            ? $message('header_set_by_transport', [':name' => $name])
            : null;
    }

    /**
     * The keys of the connector's `credential_parts`, which a basic user and an
     * extra header's placeholders may name.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, true>
     */
    private static function partKeys(array $descriptor): array
    {
        $keys = [];
        $parts = $descriptor['credential_parts'] ?? null;
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && is_string($part['key'] ?? null) && trim($part['key']) !== '') {
                    $keys[trim($part['key'])] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * Whether the key names a `credential_parts` field declared `secret: false`.
     * A field without the flag counts as secret; `provider_fields` do not count.
     *
     * @param  array<string, mixed>  $descriptor
     */
    private static function isPlainCredentialPart(array $descriptor, string $key): bool
    {
        $parts = CredentialFields::normalize($descriptor['credential_parts'] ?? null);
        if ($parts === null) {
            return false;
        }

        foreach ($parts as $part) {
            if ($part['key'] === $key && ($part['secret'] ?? true) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * A value as a sentence shows it.
     */
    private static function shown(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : get_debug_type($value);
    }

    /**
     * What is wrong with a declared suggestion, or null when nothing is.
     *
     * @param  array<string, bool>  $plain  the keys of this list's fields declared not secret
     */
    private static function suggestionProblem(mixed $raw, string $self, array $plain): ?string
    {
        if (! is_array($raw)) {
            return 'it must be a mapping of method, url, body and value_at';
        }
        $unknown = array_diff(array_keys($raw), CredentialFields::SUGGESTION_KEYS);
        if ($unknown !== []) {
            return 'unknown key(s) '.implode(', ', $unknown).'; allowed: '.implode(', ', CredentialFields::SUGGESTION_KEYS);
        }
        $suggest = CredentialFields::normalizeSuggestion($raw);
        if ($suggest === null) {
            return 'url is required';
        }
        if (! in_array($suggest['method'], CredentialFields::SUGGESTION_METHODS, true)) {
            return 'method must be GET or POST';
        }
        $url = (string) $suggest['url'];
        if (! str_starts_with($url, '{') && ! preg_match('~^https?://~i', $url)) {
            return 'url must start with http(s):// or with a {FIELD}';
        }
        if (array_key_exists('body', $suggest)) {
            if ($suggest['method'] !== 'POST') {
                return 'a body is sent only with POST';
            }
            if (! is_array($suggest['body'])) {
                return 'body must be a JSON object or array';
            }
        }
        if (preg_match(CredentialFields::VALUE_AT_REGEX, (string) $suggest['value_at']) !== 1) {
            return 'value_at must be a dot path such as result or data.*.name';
        }
        $names = CredentialFields::placeholdersOf($suggest);
        if ($names === []) {
            return 'it names no field: the request is built from the fields already typed, as {FIELD}';
        }
        foreach ($names as $name) {
            if ($name === $self) {
                return "it names its own field {{$name}}";
            }
            if (! isset($plain[$name])) {
                return "{{$name}} is not a field of this connector declared secret: false";
            }
        }

        return null;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }
}
