# cerase-connector-schema

The shape of a Cerase connector descriptor, as a Composer library: the
Filament v5 form sections that edit it and the validation rules that check it.
Two applications use it, so the form a connector is published with and the
form a customer registers a custom connector with are the same component:

- the **Cerase Marketplace** publisher form (`PackageResource`, in
  `cerase-marketplace`), and
- the **control-plane** custom-connector form (`McpServerResource`, in
  `cerase-core`), whose registrar also runs the rules server-side.

It is a library and nothing else: no image, no service, nothing in any
compose file. It runs inside whichever application requires it — the
control-plane image on every appliance, and the Marketplace image on the
management plane.

## What it owns

- **Authentication section** — `auth_kind`, `auth_registration`,
  `auth_provider`, `auth_instructions`.
- **Install section** — `install_mode`, `install_remote_url`,
  `install_command`, `install_image`, `install_env_passthrough`, `hosts`,
  `install_memory_mb`, `credential_delivery`, `credential_env`,
  `credential_scope`, `scopes`, `credential_files`, and the two field lists
  `credential_parts` and `provider_fields`.
- **Rules** — the format rules for the install command and image reference,
  the cross-field rules, and the rules every declared field obeys, as pure PHP
  functions any server-side path can call.
- **Approval declaration** — the shape of a connector's `approval_display`
  block, which says how its calls read to the person asked to approve them
  (`ApprovalDeclaration`).
- **Batch limits** — the shape of a connector's `batch_limits` block, which
  says which argument of a tool is a list and the most items one call takes
  (`BatchLimits`).
- **Hosts** — the shape of a connector's `hosts` list, which says which hosts
  its runner reaches outside the platform, and its `refused_hosts` list, the
  hosts its runner is refused on purpose (`Hosts`).
- **State** — the shape of a connector's `install_state` block, the one
  directory it keeps across a recreated container, how large it may grow and
  whether the server stays running (`State`).
- **Memory** — the optional `install_memory_mb`, a whole number of megabytes
  from 256 to 4096 that the connector's container gets for its runner and for
  its browser sign-in; absent means the platform's default, 512 MB today;
  valid on a connector installed with a command or an image, a violation on
  one reached at its own address (`Memory`).
- **Login** — the shape of a connector's `auth_login` block, which says how a
  sign-in made in the connector's own browser runs, the steps the person
  follows and how long a code it prints lasts, and the rules that check it
  (`Login`).
- **Labels** in English and Italian (`Labels::LOCALES`).

The *Identity* section is not here: the Marketplace keys a package by
`type` / `name` / `git_url` / `tags`, the control-plane keys a connector by
`slug` / `display_name`, so each application keeps its own and appends the two
shared sections after it.

## Install

The package is not on Packagist. A consumer requires it from this repository
and a version tag:

```jsonc
"repositories": [
    { "type": "vcs", "url": "https://github.com/cerase-ai/cerase-connector-schema.git" }
],
"require": {
    "cerase-ai/cerase-connector-schema": "^0.4"
}
```

Requires PHP 8.3+ and `filament/filament` ^5.0.

## Usage

Build both sections from one `ConnectorSchemaConfig` and put them in the form
after your own Identity fields:

```php
use Cerase\ConnectorSchema\AuthSection;
use Cerase\ConnectorSchema\ConnectorSchemaConfig;
use Cerase\ConnectorSchema\InstallSection;
use Filament\Schemas\Components\Utilities\Get;

// Marketplace: English labels, all four install modes (`none` = clone the
// repo), cross-field rules on, sections shown only for connector packages.
$config = ConnectorSchemaConfig::make()
    ->locale('en')
    ->installModes(['remote_url', 'command', 'image', 'none'])
    ->strictCrossField()
    ->visibleWhen(fn (Get $get): bool => $get('type') === 'connector');

return $schema->components([
    // ... the app's own Identity section ...
    AuthSection::make($config),
    InstallSection::make($config),
]);
```

```php
// Control-plane: Italian labels, no `none` mode, cross-field rules on, and
// every descriptor field locked once the connector is created.
$config = ConnectorSchemaConfig::make()
    ->locale('it')
    ->withoutNoneMode()
    ->strictCrossField()
    ->disabledWhen(fn (string $operation): bool => $operation !== 'create');
```

Every setter returns a new instance, so a base config can be specialised
without side effects.

### Configuration

| Method | Purpose | Default |
| --- | --- | --- |
| `installModes(array $modes)` | Install modes offered, in this order | `['remote_url','command','image','none']` |
| `withoutNoneMode()` | Drop `none` (clone the repo) from the offered modes | — |
| `locale(string $locale)` | Label catalog: `en` or `it` | `en` |
| `visibleWhen(Closure $gate)` | Show both sections only when `fn (Get): bool` is true | always visible |
| `disabledWhen(Closure $gate)` | Disable every descriptor field when truthy; the closure goes straight to Filament's `->disabled()`, so it may inject `$operation`, `$get`, `$record` | editable |
| `strictCrossField(bool $on = true)` | Make the two cross-field rules required on the form | off |
| `publishedByOthers(bool $on = true)` | The connector is published by somebody else: its image must be pinned by digest and its remote URL must be `https` on a public host name, or a `{FIELD}` template naming a field declared `secret: false` | off |

`AuthSection::make($config)` and `InstallSection::make($config)` each return a
Filament `Section`. The Install section includes the two field-list repeaters,
also available on their own as `FieldsRepeater::credentialParts($config)` and
`FieldsRepeater::providerFields($config)`.

## Rules

```php
use Cerase\ConnectorSchema\Rules;

Rules::COMMAND_REGEX;              // '~^[A-Za-z0-9 \-_./:@%+]+$~'
Rules::IMAGE_REGEX;                // '~^[A-Za-z0-9._/:@\-+]+$~'
Rules::commandRule();              // 'regex:…' as a Laravel rule string
Rules::imageRule();
Rules::commandIsValid($string);    // bool
Rules::imageIsValid($string);      // bool
Rules::isPinnedImage($string);     // bool: ends in @sha256: and 64 lowercase hex
Rules::isPublicHttpsUrl($string);  // bool: https, no IP literal, no single label, no localhost

Rules::crossFieldViolations($descriptor);  // list<string> of codes, empty = valid
Rules::crossFieldViolationMessage($code, 'it');  // one violation code as a sentence
Rules::authKindRule('it');                 // Laravel rule closure refusing an unserved kind
Rules::fieldViolations($descriptor);       // list of {code, list, key, detail}
Rules::fieldViolationMessage($violation, 'it');  // one violation as a sentence
Rules::headerViolations($descriptor);      // list<string> of sentences, empty = valid
Rules::isReservedHeader($name);            // bool: a header the transport or the platform sets
```

The command rule allows no quoting, pipes, redirection, substitution or
chaining, because the command is handed to a sandboxed runner; the image rule
keeps an image reference from breaking out of the `docker` argument.

**Cross-field rules** (`crossFieldViolations`; the first two become
`->required()` on the form when `strictCrossField()` is on):

- `auth_provider_required` — `auth_kind` is `oauth2` and `auth_provider` is
  blank;
- `credential_env_required` — `credential_delivery` is `env` and
  `credential_env` is blank;
- `auth_kind_not_served` — `auth_kind` is a kind no consumer can connect yet,
  refused on the form whatever `strictCrossField()` says.

The first two are off by default on the form; both applications turn them on.
The last is always refused.

## The fields a connector asks for

`credential_parts` are the values one account is made of, typed on the connect
form; `provider_fields` are the values of the connector's OAuth app beyond its
client ID and secret, typed once by an administrator. Each field is
`{key, label, help, secret, optional}`; `help` is one sentence saying where the
value is found in the product the connector talks to, and every form shows it
under the field.

```yaml
credential_parts:
  - key: INSTANCE_URL
    label: Instance URL
    secret: false
    help: The address you open the app at, for example https://acme.example.com.
  - key: DATABASE
    label: Database
    secret: false
    help: Shown on the app's login page, under the password.
    suggest:
      method: POST                      # GET (default) or POST
      url: "{INSTANCE_URL}/api/databases"
      body: {params: {}}                # POST only; its strings may name fields
      value_at: result                  # dot path into the JSON answer; * walks a list
  - key: API_KEY
    label: API key
    help: Profile → Security → New API key.
```

`secret` defaults to true and `optional` to false. A field of
`credential_parts` may declare `suggest`: a request the platform makes once the
fields it names are typed, and where in the answer the value sits. One value
fills the field, several are offered as a choice, none leaves it to the person.
It may name only fields of the same list declared `secret: false`, never its
own; `provider_fields` may not declare one.

`fieldViolations()` refuses a key that is not a valid variable name or is
repeated, a missing label or `help`, a non-boolean flag, a malformed
suggestion, and a connector with `auth_kind: bearer` that declares no
`credential_parts`. The repeaters run the per-field rules on save; the
bearer-without-fields rule is enforced by the server-side caller.
`CredentialFields::normalize($formState)` turns what a form or a YAML/JSON file
holds into the list as stored.

## How a connector's key is sent

A connector whose key travels in a header declares how it is sent in an
`auth_header` block (`auth.header` in a catalogue entry):

```yaml
header:
  name: Authorization      # optional, default Authorization
  scheme: bearer           # bearer (default) sends "Bearer <key>", bare sends "<key>", basic sends "Basic base64(<user>:<key>)"
  basic_user: SITE_EMAIL   # basic only, required then: the credential part holding the user; the key is the part marked secret
  extra:                   # optional fixed headers, each value a template over credential parts
    wix-account-id: "{ACCOUNT_ID}"
```

No block means `Authorization: Bearer <key>`. The key is the `credential_parts`
field marked `secret: true`. `Rules::headerViolations($descriptor)` refuses a
block outside `delivery: header`, an unknown scheme, a `basic` block without
`basic_user`, a name or value that could split a header, a placeholder
naming no declared part, a header the transport sets on every request
(`Rules::HEADERS_SET_BY_TRANSPORT`, such as `Host` or `Mcp-Session-Id`) and a
header starting with `X-Cerase-`.

## How a sign-in in the connector's own browser runs

`auth_login` (`auth.login` in a catalogue entry and a `cerase.json`) is declared
by a connector whose `auth_kind` is `browser`, and only by one. The sign-in runs
in the connector's own image and is kept in its `install_state`.

```yaml
auth_login:
  args: ["--login"]          # the arguments its image runs with for the sign-in
  port: 6080                 # optional: where it serves the page the person signs in on
  steps:                     # optional: what the person does, shown above the code
    it:
      - Apri l'app Esempio sul telefono.
      - Tocca Impostazioni → Dispositivi → Collega un dispositivo.
      - Inquadra il codice qui sotto.
    en:
      - Open the Esempio app on your phone.
      - Tap Settings → Devices → Link a device.
      - Scan the code below.
  code_seconds: 160          # optional: how long one printed code lasts
```

| Key | Rule |
| --- | --- |
| `args` | 1 to 8 arguments, each 1 to 100 characters of letters, digits and `_ . / : = @ % + -`. |
| `port` | A whole number from 1024 to 65535, other than 3000 and 3001. Absent or null when the sign-in prints a QR code instead. |
| `steps` | A mapping from a language (`en`, `it`, the `Labels::LOCALES`) to its list of steps. `it` is required once `steps` is declared. Each list holds 1 to 8 steps; a step is one line of 1 to 200 characters of plain text, with no `<` and no control character. |
| `code_seconds` | A whole number from 10 to 900, declared only by a sign-in that prints a code, so with no `port`. |

```php
use Cerase\ConnectorSchema\Login;

Login::violations($descriptor, 'it');  // list<string>, empty = valid
Login::normalize($formState);          // the block as stored, or null when nothing is declared
Login::steps($login, 'en');            // list<string>: the steps in that language, else in Italian
Login::codeSeconds($login);            // ?int: the declared lifetime of a code
```

`normalize()` returns `args` and `port`, and adds `steps` and `code_seconds`
only when they are declared. A form may hold a language's steps as one string of
lines; `normalize()` splits it, trims each step and drops blank ones. `steps()`
returns the steps of the language asked for when it is declared, otherwise the
Italian ones, and nothing when the block breaks a steps rule, so a declaration
that a consumer did not check never reaches a page. `codeSeconds()` returns null
unless the value is valid.

## The approval declaration

`approval_display` is the part of a descriptor that says how the connector's
calls read in an approval: per tool, the action in words (`sentences`), the
same action done (`outcomes`) and what approving does (`approving`), plus the
words for argument keys, choices, record names and what a long list of records is
summarised by, recipients and attachments.
The class docblock of `src/ApprovalDeclaration.php` shows every key with an
example.

```php
use Cerase\ConnectorSchema\ApprovalDeclaration;

ApprovalDeclaration::violations($block);   // list<string>, empty = valid; null is valid
ApprovalDeclaration::missingFor($block, ['send_email', 'draft_email']);
                                           // the tools lacking a sentence or what approving does
ApprovalDeclaration::KEYS;                 // the keys a declaration may carry
ApprovalDeclaration::RECIPIENT_ROLES;      // to, cc, bcc
```

`violations()` returns one sentence per defect, each naming the key, so a
caller that refuses the block can throw with the first or show them all.
`missingFor()` takes the names of the tools that ask approval, that is every
write, and returns those the block does not cover with both a `sentences` and
an `approving` entry, in the order given. An entry keyed by the argument that
names the operation, as Twenty's `execute_tool: {toolName: {...}}`, covers its
tool when it words at least one operation.

`tests/fixtures/approval-declarations.yaml` is a copy of every declaration in
cerase-core's connector catalogue, and the suite requires each to be valid.

## The batch limits

`batch_limits` says, per tool, which arguments hold a list of records and the
most items one call of the tool takes. The control-plane copies it onto the
connector's row; the gateway splits a call over a limit into parts of that
size, puts them to the person as one approval listing the parts, and runs them
in order, stopping at the first that fails.

```yaml
batch_limits:
  manage_crm_objects:            # a tool of the connector
    createRequest.objects: 10    # a list, by its path in the call,
    updateRequest.objects: 10    # and the most items one call takes
```

```php
use Cerase\ConnectorSchema\BatchLimits;

BatchLimits::violations($block);   // list<string>, empty = valid; null is valid
```

A path is keys of the call's arguments joined by dots, never a position in a
list, and a limit is a whole number of at least 1. A call carrying items in two
of one tool's lists cannot be split, since every part would repeat the other
list, so the gateway refuses it before anybody is asked and says to send the
lists in separate calls.

## The hosts a runner reaches

`hosts` says which hosts a connector's runner reaches outside the platform.
The list is read by name, so it names hosts, never ports or paths.

```yaml
hosts:                         # the hosts outside the platform its runner reaches
  - api.airtable.com           # a host by name
  - "*.googleusercontent.com"  # any subdomain of a name
  - "{ODOO_URL}"               # the host of the address a connection's field holds
hosts: ["*"]                   # any host, for a browser
hosts: []                      # none: the runner reaches only the platform's own services
```

```php
use Cerase\ConnectorSchema\Hosts;

Hosts::violations($descriptor, 'it');  // list<string>, empty = valid
Hosts::runsARunner($descriptor);       // bool
Hosts::normalize($formState);          // list<string> as stored
Hosts::fieldOf('{ODOO_URL}');          // 'ODOO_URL'
Hosts::reaches($hosts, 'cs.metrics.example');  // bool
```

Only a connector with an install command or image declares it, and must. A
connector reached at its own address declares none, or only the `{FIELD}` its
address starts with. `*` is alone, since it already means any host. A `{FIELD}` names a field declared `secret: false`. A
name without a dot is refused because the platform's own services are reached
through the runner's networks and are never listed. The form field stays
editable when `disabledWhen` locks the rest. An empty field in a form is
stored as `[]`, a declaration that the runner reaches nothing outside the
platform.

A browser connector's pages call hosts the connector does not need. Listing
them in `refused_hosts` keeps the egress proxy refusing them and tells the
platform the refusal is expected. It takes the same syntax as a `hosts` name,
`name` or `*.name`, never `*` or `{FIELD}`, only on a connector with a runner,
and none may be reached by `hosts`: the suffix rule means `*.x` covers its
subdomains, never `x`.

```yaml
refused_hosts:
  - cs.metrics.example          # called by the pages it opens, refused on purpose
```

## A remote address completed by whoever connects

A connector reached at its own address may leave the whole host to the person
who connects, as one `{FIELD}` placeholder followed only by a path:

```yaml
install: {mode: remote_url, remote_url: "{ACME_URL}/mcp"}
credential_parts:
  - key: ACME_URL
    label: Server URL
    help: The address you open the server at.
    secret: false
    optional: false
  - key: ACME_API_KEY
    label: API key
    help: The key you sign in with.
    secret: true
    optional: false
hosts: ["{ACME_URL}"]
```

The placeholder must be the whole host, followed only by a path such as
`/mcp`. It is refused when a scheme or host comes before it, or when it carries
a port, an `@`, a query, a fragment or a second placeholder, a path starting
with `//`, or a field not declared `secret: false` in `credential_parts`. The
same rule applies whether the connector is published by others or not; a plain
address of a connector published by others must still be https on a public host
name. Its `hosts` may list only that field, as `["{ACME_URL}"]`.

```php
use Cerase\ConnectorSchema\Rules;

Rules::isRemoteUrlTemplate($url);              // bool: holds a { or }
Rules::remoteUrlTemplateKey($url);             // KEY of a well-formed template, or null
Rules::remoteUrlViolations($descriptor, true, 'it');  // list<string>, empty = valid
```

## The memory a container gets

`install_memory_mb` is the memory a connector's container gets, in megabytes,
for its runner and for its browser sign-in.

```yaml
install_memory_mb: 512         # optional; the platform default is 512 MB today
```

```php
use Cerase\ConnectorSchema\Memory;

Memory::violations($descriptor, 'it');  // list<string>, empty = valid
Memory::normalize($formState);          // ?int as stored
```

The value is a whole number of megabytes from 256 to 4096. Absent means the
platform's default, 512 MB today. It is valid on a connector installed with a
command or an image, and a violation on one reached at its own address, which
runs no container.

## Tests

```bash
composer install
./run-tests.sh                 # everything CI can refuse a push on
./run-tests.sh phpunit [args]  # the suite only
./run-tests.sh tooling         # vendored scripts against their pin
./run-tests.sh docs            # docs parity
./run-tests.sh comments        # comment convention on the commits about to be pushed
./run-tests.sh secrets         # secrets guard
./run-tests.sh gitleaks        # secret scan of the history
```

The suite is plain PHPUnit with no Laravel or Filament boot. Without a host
PHP, `./run-tests.sh` builds and caches a `php:8.4-cli` image with `intl`
(name overridable with `CONNECTOR_SCHEMA_TEST_IMAGE`). `gitleaks` must be
installed for its tier; the runner prints the install command when it is not.

The section builders need a booted Filament app, so their behaviour is tested
in the consuming applications' form tests; this suite checks the rules, the
approval declaration, the batch limits, the hosts, the config, and that each
builder exposes a static `make(ConnectorSchemaConfig)`.

`scripts/docs-parity.sh`, `scripts/comment-check.sh`, `scripts/secrets-guard.sh`,
their two helpers and `.github/workflows/dependabot-auto-merge.yml` are copies
of `cerase-core`'s, written by `cerase-core/scripts/sync-tooling.sh` and pinned
by `scripts/TOOLING.sha256`. Change them in `cerase-core`; a copy edited here
fails the pin check.

## CI and releases

`.github/workflows/ci.yml` runs on every push to `main`, every pull request and
every `v*` tag: the tooling pin, docs parity, comment convention, secrets
guard and PHPUnit on PHP 8.3 and 8.4, plus a `gitleaks` scan of the full
history that blocks the push. `dependabot-auto-merge.yml` merges Dependabot's
patch and minor updates once the other checks pass.

A release is a `vX.Y.Z` tag. The consumers resolve the package by tag through
Composer, so a change reaches them only after a new tag and a `composer update
cerase-ai/cerase-connector-schema` in each application.

## License

MIT — see [LICENSE](LICENSE). Report a vulnerability privately, as
[`SECURITY.md`](SECURITY.md) describes; how to contribute is in
[`CONTRIBUTING.md`](CONTRIBUTING.md).
