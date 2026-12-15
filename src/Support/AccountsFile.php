<?php

namespace AmirGaberDev\BugHub\Support;

/**
 * The text of `app/BugHub/Accounts.php`, as the hub's server card shows it («يدويًا بدلًا من bughub:setup»): the project's
 * type words with their models. Written here from values (never from code the hub sends), each checked first.
 */
class AccountsFile
{
    private const CLASS_NAME = '/^[A-Za-z_]\w*(\\\\[A-Za-z_]\w*)*$/';

    private const COLUMN = '/^[A-Za-z_]\w*$/';

    /**
     * The hub's types, only what may be written in code: a word, and a class name and column names that are ones.
     *
     * @return array<int, array{word: string, name: string, model: ?string, phone: ?string, label: ?string}>
     */
    public static function types(mixed $types): array
    {
        $out = [];
        foreach (is_array($types) ? $types : [] as $t) {
            if (! is_array($t) || ! is_string($t['word'] ?? null) || trim($t['word']) === '') {
                continue;
            }
            $is = fn (string $key, string $rule) => is_string($t[$key] ?? null) && preg_match($rule, ltrim($t[$key], '\\')) ? ltrim($t[$key], '\\') : null;
            $name = is_string($t['name'] ?? null) && $t['name'] !== '' ? $t['name'] : $t['word'];
            $out[] = ['word' => $t['word'], 'name' => str_replace(["\r", "\n", '*/', '?>'], ' ', $name), 'model' => $is('model', self::CLASS_NAME),
                'phone' => $is('phone_column', self::COLUMN), 'label' => $is('name_column', self::COLUMN)];
        }

        return $out;
    }

    /** @param array $types from types(); one without a model is left as a comment: a guessed model would name the wrong person */
    public static function code(array $types, string $namespace = 'App\\BugHub'): string
    {
        $q = fn (string $v) => var_export($v, true);
        $tables = implode("\n", array_map(fn ($t) => $t['model'] !== null
            ? '        ' . $q($t['word']) . ' => \\' . $t['model'] . '::class,'
            : '        // ' . str_replace(["\r", "\n", '?>'], ' ', $q($t['word'])) . ' => your model for «' . $t['name'] . '»: none in the hub\'s card yet', $types));
        $own = array_filter($types, fn ($t) => $t['model'] !== null && ($t['phone'] !== null || $t['label'] !== null));
        $columns = implode("\n", array_map(fn ($t) => '        ' . $q($t['word']) . ' => [' . $q($t['phone'] ?? 'phone') . ', ' . $q($t['label'] ?? 'name') . '],', $own));
        $columns = $columns === '' ? '' : "\n    // the phone and the name columns, where they are not «phone» and «name»\n    private array \$columns = [\n{$columns}\n    ];\n";
        $phone = $columns === '' ? "'phone'" : "\$this->columns[\$type][0] ?? 'phone'";
        $name = $columns === '' ? "'name'" : "\$this->columns[\$type][1] ?? 'name'";

        return strtr(self::TEMPLATE, ['{namespace}' => $namespace, '{tables}' => $tables, '{columns}' => $columns, '{phone}' => $phone, '{name}' => $name]) . "\n";
    }

    private const TEMPLATE = <<<'PHP'
<?php

namespace {namespace};

use AmirGaberDev\BugHub\Contracts\AccountResolver;
use AmirGaberDev\BugHub\Support\Account;

class Accounts implements AccountResolver
{
    // the word your apps send as the account type => its model
    private array $tables = [
{tables}
    ];
{columns}
    public function findByPhone(string $phone, ?string $app = null, bool $other = false): ?Account
    {
        foreach ($this->tables as $type => $model) {
            if ($row = $model::firstWhere({phone}, $phone)) {
                return $this->account($type, $row);
            }
        }

        return null;
    }

    public function find(string $type, int|string $id): ?Account
    {
        $model = $this->tables[$type] ?? null;
        $row = $model ? $model::find($id) : null;

        return $row ? $this->account($type, $row) : null;
    }

    public function identify(object $notifiable): ?Account
    {
        foreach ($this->tables as $type => $model) {
            if ($notifiable instanceof $model) {
                return $this->account($type, $notifiable);
            }
        }

        return null;
    }

    /** @return array<string, string> the word => its model: `php artisan bughub:deployed` tells the hub */
    public function map(): array
    {
        return $this->tables;
    }

    private function account(string $type, $row): Account
    {
        return new Account(type: $type, id: $row->id, name: $row->{{name}}, phone: $row->{{phone}});
    }
}
PHP;
}
