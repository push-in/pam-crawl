<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/**
 * @internal Emits PHP source for readonly DTOs equivalent to a Schema, using the
 * attribute extractor (#[Item], #[Css], #[XPath], #[Regex], #[Each], #[Lower]...).
 */
final class SchemaClassWriter
{
    /** @var array<string, true> */
    private array $uses = [];
    /** @var array<int, string> class sources, in emission order */
    private array $classes = [];
    /** @var array<string, true> */
    private array $names = [];

    public function write(Schema $schema, string $className): string
    {
        $this->uses = ['Item' => true];
        $this->classes = [];
        $this->names = [];
        $className = ltrim($className, '\\');
        $pos = strrpos($className, '\\');
        $namespace = $pos === false ? null : substr($className, 0, $pos);
        $short = self::identifier($pos === false ? $className : substr($className, $pos + 1), true);
        $this->names[$short] = true;
        $fields = array_merge(
            array_map(static fn (array $f) => $f + ['selector' => ':scope'], $schema->baseFields),
            $schema->fields,
        );
        $this->emit($short, $fields, $schema->xpath, '#[Item(' . self::export($schema->baseSelector) . ')]');
        ksort($this->uses);
        $php = "<?php\n\ndeclare(strict_types=1);\n\n";
        if ($namespace !== null && $namespace !== '') {
            $php .= "namespace $namespace;\n\n";
        }
        foreach (array_keys($this->uses) as $use) {
            $php .= "use Pam\\Crawl\\Extract\\$use;\n";
        }
        return $php . "\n" . implode("\n", $this->classes);
    }

    /** @param list<array<string, mixed>> $fields */
    private function emit(string $short, array $fields, bool $xpath, ?string $classAttribute = null): void
    {
        $index = count($this->classes);
        $this->classes[] = '';
        $params = [];
        foreach ($fields as $field) {
            $params[] = $this->param($short, $field, $xpath);
        }
        $code = $classAttribute !== null ? $classAttribute . "\n" : '';
        $code .= "final readonly class $short\n{\n    public function __construct(\n";
        $code .= implode('', array_map(static fn (string $p) => $p . ",\n", $params));
        $code .= "    ) {\n    }\n}\n";
        $this->classes[$index] = $code;
    }

    /** @param array<string, mixed> $field */
    private function param(string $owner, array $field, bool $xpath): string
    {
        $fieldName = self::str($field['name'] ?? null);
        $name = self::identifier($fieldName, false);
        $type = $field['type'];
        $pad = '        ';
        if ($type === 'computed') {
            return $pad . '// computed field "' . $fieldName . '" has no attribute equivalent (compute it in the class)' . "\n"
                . $pad . 'public mixed $' . $name . ' = null';
        }
        if (isset($field['source'])) {
            return $pad . '// field "' . $fieldName . '" reads a sibling (' . self::str($field['source']) . '); not expressible as an attribute' . "\n"
                . $pad . 'public ?string $' . $name . ' = null';
        }
        $selector = self::str($field['selector'] ?? ':scope');
        if (in_array($type, ['nested', 'list', 'nested_list'], true)) {
            $sub = $this->className($owner . self::identifier($fieldName, true));
            $this->emit($sub, self::fields($field['fields'] ?? []), $xpath);
            if ($type === 'nested') {
                return $pad . '#[' . $this->source($selector, $xpath, []) . "]\n" . $pad . "public ?$sub \$$name = null";
            }
            $this->uses['Each'] = true;
            return $pad . '#[' . $this->source($selector, $xpath, ['all' => true]) . ', Each(' . $sub . "::class)]\n"
                . $pad . "public array \$$name = []";
        }
        $steps = (array) $type;
        $attrs = [];
        $named = [];
        if (in_array('attribute', $steps, true)) {
            $named['attr'] = self::str($field['attribute']);
        } elseif (in_array('html', $steps, true)) {
            $named['html'] = true;
        }
        $regex = in_array('regex', $steps, true) && isset($field['pattern']);
        if (!($regex && $steps === ['regex'] && !isset($field['selector']))) {
            $attrs[] = $this->source($selector, $xpath, $named);
        }
        if ($regex) {
            $this->uses['Regex'] = true;
            $group = $field['group'] ?? 1;
            $attrs[] = 'Regex(' . self::export(self::str($field['pattern'])) . ($group !== 1 ? ', ' . self::export($group) : '') . ')';
        }
        foreach ((array) ($field['transform'] ?? []) as $transform) {
            $attr = match (strtolower(self::str($transform))) {
                'lowercase', 'lower' => 'Lower',
                'uppercase', 'upper' => 'Upper',
                'strip', 'trim' => 'Trim',
                default => null,
            };
            if ($attr !== null) {
                $this->uses[$attr] = true;
                $attrs[] = $attr;
            }
        }
        $default = array_key_exists('default', $field) ? self::export($field['default']) : 'null';
        $phpType = match (true) {
            !array_key_exists('default', $field) || $field['default'] === null => '?string',
            is_int($field['default']) => 'int|string',
            is_float($field['default']) => 'float|string',
            is_bool($field['default']) => 'bool|string',
            default => 'string',
        };
        return $pad . '#[' . implode(', ', $attrs) . "]\n" . $pad . "public $phpType \$$name = $default";
    }

    /** @param array<string, mixed> $named */
    private function source(string $selector, bool $xpath, array $named): string
    {
        $isXPath = Select::isXPath($selector, $xpath);
        $class = $isXPath ? 'XPath' : 'Css';
        $this->uses[$class] = true;
        if ($isXPath) {
            unset($named['html']);
        }
        $args = [self::export($selector)];
        foreach ($named as $key => $value) {
            $args[] = $key . ': ' . self::export($value);
        }
        return $class . '(' . implode(', ', $args) . ')';
    }

    private function className(string $candidate): string
    {
        $name = $candidate;
        for ($i = 2; isset($this->names[$name]); ++$i) {
            $name = $candidate . $i;
        }
        $this->names[$name] = true;
        return $name;
    }

    private static function identifier(string $name, bool $studly): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_]+/', '_', $name) ?? 'field';
        if ($studly) {
            $clean = str_replace(' ', '', ucwords(str_replace('_', ' ', $clean)));
        }
        if ($clean === '' || ctype_digit($clean[0])) {
            $clean = ($studly ? 'C' : 'f') . $clean;
        }
        return $clean;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }

    /** @return list<array<string, mixed>> */
    private static function fields(mixed $fields): array
    {
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $clean = [];
            foreach ($field as $k => $v) {
                if (is_string($k)) {
                    $clean[$k] = $v;
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    private static function export(mixed $value): string
    {
        return match (true) {
            is_string($value) => "'" . addcslashes($value, "'\\") . "'",
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_int($value), is_float($value) => var_export($value, true),
            is_array($value) => '[' . implode(', ', array_map(
                static fn ($k, $v) => (array_is_list($value) ? '' : self::export($k) . ' => ') . self::export($v),
                array_keys($value),
                $value,
            )) . ']',
            default => 'null',
        };
    }
}
