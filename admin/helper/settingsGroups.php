<?php

/**
 * Sort the settings of a section into its groups, see lib/settingsgroups.inc.php.
 * Settings without a group come last, in a group without a name.
 *
 * @param array<string, mixed>                             $fields
 * @param array<string, array<int, string|list<string>>>   $groups
 *
 * @return list<array{name: string, rows: list<list<string>>}>
 */
function groupSettings(array $fields, array $groups): array
{
    $settings = array_filter($fields, 'is_array');
    $sorted = [];
    foreach ($groups as $name => $rows) {
        $found = [];
        foreach ($rows as $keys) {
            $keys = array_values(array_filter((array) $keys, static fn (string $key): bool => isset($settings[$key])));
            if ($keys !== []) {
                $found[] = $keys;
                $settings = array_diff_key($settings, array_flip($keys));
            }
        }
        $sorted[] = ['name' => (string) $name, 'rows' => $found];
    }
    $sorted[] = ['name' => '', 'rows' => array_map(static fn (string $key): array => [$key], array_keys($settings))];

    return array_values(array_filter($sorted, static fn (array $group): bool => $group['rows'] !== []));
}
