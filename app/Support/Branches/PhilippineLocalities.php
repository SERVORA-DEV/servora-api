<?php

namespace App\Support\Branches;

use Illuminate\Support\Str;

class PhilippineLocalities
{
    private static ?array $places = null;

    private ?array $names = null;

    public function all(): array
    {
        return self::$places ??= array_column(json_decode(
            file_get_contents(resource_path('data/philippine-localities.json')), true, flags: JSON_THROW_ON_ERROR,
        )['localities'], null, 'code');
    }

    public function find(string $code): ?array
    {
        return $this->all()[$code] ?? null;
    }

    /** Resolve the locality from a comma-separated address, using province/region to break ties. */
    public function fromAddress(string $address): ?string
    {
        $parts = array_values(array_filter(array_map(
            fn ($value) => preg_replace('/^municipality of /', '', self::key($value)), explode(',', $address),
        )));
        $this->names ??= $this->index();
        $context = [];

        foreach (array_reverse($parts) as $part) {
            $codes = $this->names['places'][$part] ?? [];
            if (isset($this->names['areas'][$part]) && ! in_array($part, $context, true)) {
                $context[] = $part;

                continue;
            }
            if (count($codes) === 1) {
                return $codes[0];
            }
            if ($codes !== []) {
                $matches = array_values(array_filter($codes, function ($code) use ($context) {
                    $place = $this->find($code);

                    return in_array(self::key($place['province'] ?? ''), $context, true);
                }));
                if (count($matches) === 1) {
                    return $matches[0];
                }
                $matches = array_values(array_filter($matches ?: $codes, function ($code) use ($context) {
                    return array_intersect(self::labels($this->find($code)['region']), $context) !== [];
                }));

                return count($matches) === 1 ? $matches[0] : null;
            }
            $context[] = $part;
        }

        return null;
    }

    private function index(): array
    {
        $names = [];
        $areas = array_fill_keys(['metro manila', 'metropolitan manila', 'ncr', 'national capital region', 'philippines', 'pilipinas'], true);
        foreach ($this->all() as $place) {
            foreach ([$place['name'], ...$place['aliases']] as $name) {
                foreach (self::labels($name) as $label) {
                    $names[$label][$place['code']] = $place['code'];
                    // Some address providers use the bare name of a city.
                    $bare = preg_replace('/^(city|municipality) of | city$/', '', $label);
                    $names[$bare][$place['code']] = $place['code'];
                }
            }
            foreach ([$place['province'], $place['region']] as $area) {
                foreach (self::labels($area ?? '') as $label) {
                    $areas[$label] = true;
                }
            }
        }

        return ['places' => array_map('array_values', $names), 'areas' => $areas];
    }

    private static function labels(string $value): array
    {
        preg_match('/^(.+?)\s*\(([^)]+)\)/u', $value, $parts);

        return array_values(array_filter(array_unique(array_map(self::key(...), $parts ?: [$value]))));
    }

    private static function key(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($value))));
    }
}
