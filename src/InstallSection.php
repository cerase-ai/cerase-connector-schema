<?php

declare(strict_types=1);

namespace Cerase\ConnectorSchema;

use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

/**
 * The shared "Install" section of the connector descriptor: how the
 * control-plane installs the connector directly from the registry (no git
 * clone). The install mode reveals only its matching field, and the credential
 * fields appear only when the connector authenticates.
 *
 * The install command / image are format-validated at the publishing boundary
 * via {@see Rules} (shell-metachar block / OCI ref), and the declared fields
 * by {@see Rules::fieldViolations()}. The hosts a runner reaches are edited
 * here too, keeping the declaration next to the mode that needs it. The
 * offered install modes, labels, section visibility, and the OPTIONAL strict
 * `credential_env`-required-for-env rule come from the config; every field
 * name is part of the shared descriptor contract.
 */
final class InstallSection
{
    public static function make(ConnectorSchemaConfig $config): Section
    {
        // credential_env is required-for-delivery=env ONLY under the opt-in
        // strict cross-field rules (off by default → marketplace behavior kept).
        $credentialEnv = TextInput::make('credential_env')
            ->label($config->label('credential.env.label'))
            ->helperText($config->label('credential.env.helper'))
            ->visible(fn (Get $get): bool => $get('credential_delivery') === 'env');

        if ($config->isStrictCrossField()) {
            $credentialEnv->required(fn (Get $get): bool => $get('credential_delivery') === 'env');
        }

        $remoteUrl = TextInput::make('install_remote_url')
            ->label($config->label('install.remote_url.label'))
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => $get('install_mode') === 'remote_url')
            ->required(fn (Get $get): bool => $get('install_mode') === 'remote_url')
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                // A template is checked by the rule below; any other value is a URL.
                if (! Rules::isRemoteUrlTemplate((string) $value) && ! Str::isUrl((string) $value)) {
                    $fail((string) trans('validation.url'));
                }
            })
            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $config): void {
                $descriptor = [
                    'install_remote_url' => $value,
                    'credential_parts' => $get('credential_parts'),
                ];
                foreach (Rules::remoteUrlViolations($descriptor, $config->isPublishedByOthers(), $config->getLocale()) as $violation) {
                    $fail($violation);
                }
            });

        $image = TextInput::make('install_image')
            ->label($config->label('install.image.label'))
            ->helperText($config->label('install.image.helper'))
            ->columnSpanFull()
            // An OCI image ref — reject anything that could break out of
            // the docker argument.
            ->rule(Rules::imageRule())
            ->validationMessages(['regex' => $config->label('install.image.regex_message')])
            ->visible(fn (Get $get): bool => $get('install_mode') === 'image')
            ->required(fn (Get $get): bool => $get('install_mode') === 'image');

        if ($config->isPublishedByOthers()) {
            $image->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($config): void {
                if (! Rules::isPinnedImage((string) $value)) {
                    $fail($config->label('install.image.digest_message'));
                }
            });
        }

        $fields = [
                Select::make('install_mode')
                    ->label($config->label('install.mode.label'))
                    ->options($config->installModeOptions())
                    ->native(false)
                    ->live()
                    ->columnSpanFull()
                    ->helperText($config->label('install.mode.helper')),
                $remoteUrl,
                TextInput::make('install_command')
                    ->label($config->label('install.command.label'))
                    ->helperText($config->label('install.command.helper'))
                    ->columnSpanFull()
                    // This string is served to the sandboxed runner — block
                    // shell metacharacters at the publishing boundary.
                    ->rule(Rules::commandRule())
                    ->validationMessages(['regex' => $config->label('install.command.regex_message')])
                    ->visible(fn (Get $get): bool => $get('install_mode') === 'command')
                    ->required(fn (Get $get): bool => $get('install_mode') === 'command'),
                $image,
                TagsInput::make('install_env_passthrough')
                    ->label($config->label('install.env_passthrough.label'))
                    ->helperText($config->label('install.env_passthrough.helper'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => in_array($get('install_mode'), ['command', 'image'], true)),
                TagsInput::make(Hosts::KEY)
                    ->label($config->label('install.hosts.label'))
                    ->helperText($config->label('install.hosts.helper'))
                    ->placeholder($config->label('install.hosts.placeholder'))
                    ->columnSpanFull()
                    ->default([])
                    ->visible(fn (Get $get): bool => in_array($get('install_mode'), Hosts::RUNNER_MODES, true))
                    // Stored as the list the runtime reads, never as a
                    // repeater's keyed items or blank entries.
                    ->dehydrateStateUsing(fn (mixed $state): array => Hosts::normalize($state))
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $config): void {
                        $descriptor = [
                            'install_mode' => $get('install_mode'),
                            'hosts' => Hosts::normalize($value),
                            'credential_parts' => CredentialFields::normalize($get('credential_parts')),
                            'provider_fields' => CredentialFields::normalize($get('provider_fields')),
                        ];
                        foreach (Hosts::violations($descriptor, $config->getLocale()) as $violation) {
                            $fail($violation);
                        }
                    }),
                TextInput::make(Memory::KEY)
                    ->label($config->label('install.memory_mb.label'))
                    ->helperText($config->label('install.memory_mb.helper'))
                    ->numeric()
                    ->visible(fn (Get $get): bool => in_array($get('install_mode'), Hosts::RUNNER_MODES, true))
                    ->dehydrateStateUsing(fn (mixed $state): ?int => Memory::normalize($state))
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $config): void {
                        // A non-blank string that is not a whole number (such as
                        // a decimal) must reach the rule as it was typed, or it
                        // would read as absent and pass silently.
                        $memory = Memory::normalize($value);
                        if ($memory === null && is_string($value) && trim($value) !== '') {
                            $memory = $value;
                        }
                        $descriptor = [
                            'install_mode' => $get('install_mode'),
                            'install_image' => $get('install_image'),
                            'install_command' => $get('install_command'),
                            Memory::KEY => $memory,
                        ];
                        foreach (Memory::violations($descriptor, $config->getLocale()) as $violation) {
                            $fail($violation);
                        }
                    }),
                Select::make('credential_delivery')
                    ->label($config->label('credential.delivery.label'))
                    ->options($config->options('credential.delivery.options'))
                    ->native(false)
                    ->live()
                    ->visible(fn (Get $get): bool => in_array($get('auth_kind'), ['bearer', 'oauth2'], true)),
                $credentialEnv,
                Select::make('credential_scope')
                    ->label($config->label('credential.scope.label'))
                    ->options($config->options('credential.scope.options'))
                    ->default('user')
                    ->native(false)
                    ->visible(fn (Get $get): bool => in_array($get('auth_kind'), ['bearer', 'oauth2', 'browser'], true)),
                TagsInput::make('scopes')
                    ->label($config->label('scopes.label'))
                    ->helperText($config->label('scopes.helper'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => $get('auth_kind') === 'oauth2'),
                Repeater::make('credential_files')
                    ->label($config->label('credential.files.label'))
                    ->helperText($config->label('credential.files.helper'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => $get('credential_delivery') === 'file')
                    ->schema([
                        TextInput::make('path')->required()->label($config->label('credential.files.path.label')),
                        Textarea::make('template')->required()->rows(3)->label($config->label('credential.files.template.label')),
                    ])
                    ->default([]),
                // The values a person types to connect an account, and the
                // OAuth app's own beyond client ID and secret: each with the
                // sentence saying where its value is found.
                FieldsRepeater::credentialParts($config),
                FieldsRepeater::providerFields($config),
        ];

        // The control-plane locks the descriptor after creation.
        // OFF by default → the marketplace keeps every field editable.
        if (($disabled = $config->getDisabledWhen()) !== null) {
            foreach ($fields as $field) {
                // The hosts say where the runner may connect, and an
                // administrator corrects them on a connector already created
                // without reinstalling it.
                if ($field->getName() === Hosts::KEY) {
                    continue;
                }
                $field->disabled($disabled);
            }
        }

        if ($config->isOfferingState()) {
            $stateFields = [
                TextInput::make('path')
                    ->label($config->label('install.state.path.label'))
                    ->helperText($config->label('install.state.path.helper'))
                    ->columnSpanFull()
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $config): void {
                        $descriptor = [
                            'install_mode' => $get('../install_mode'),
                            'install_image' => $get('../install_image'),
                            'install_command' => $get('../install_command'),
                            'install_remote_url' => $get('../install_remote_url'),
                            'install_state' => State::normalize([
                                'path' => $value,
                                'max_mb' => $get('max_mb'),
                                'keep_running' => $get('keep_running'),
                            ]),
                            'auth_kind' => $get('../auth_kind'),
                            'credential_delivery' => $get('../credential_delivery'),
                        ];
                        foreach (State::violations($descriptor, $config->getLocale()) as $violation) {
                            $fail($violation);
                        }
                    }),
                TextInput::make('max_mb')
                    ->label($config->label('install.state.max_mb.label'))
                    ->numeric(),
                Toggle::make('keep_running')
                    ->label($config->label('install.state.keep_running.label'))
                    ->default(false),
            ];

            if (($disabled = $config->getDisabledWhen()) !== null) {
                foreach ($stateFields as $field) {
                    $field->disabled($disabled);
                }
            }

            $fields[] = Fieldset::make($config->label('install.state.label'))
                ->statePath(State::KEY)
                ->columns(2)
                ->schema($stateFields)
                ->visible(fn (Get $get): bool => $get('install_mode') === 'image');
        }

        $section = Section::make($config->label('install.title'))
            ->description($config->label('install.description'))
            ->columns(2)
            ->schema($fields);

        if (($gate = $config->getSectionVisibility()) !== null) {
            $section->visible($gate);
        }

        return $section;
    }
}
