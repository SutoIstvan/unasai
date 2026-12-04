<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Помощники для разбора данных старого вебшопа (florapack_webshop, CodeIgniter).
 */
class LegacyWebshop
{
    /** Название страны в старой базе → ISO-код для UNAS. */
    public const COUNTRY_CODES = [
        'magyarország' => 'HU', 'románia' => 'RO', 'szlovákia' => 'SK', 'ausztria' => 'AT',
        'németország' => 'DE', 'szerbia' => 'RS', 'horvátország' => 'HR', 'ukrajna' => 'UA',
        'szlovénia' => 'SI', 'spanyolország' => 'ES', 'csehország' => 'CZ', 'lengyelország' => 'PL',
        'olaszország' => 'IT', 'franciaország' => 'FR', 'egyesült királyság' => 'GB', 'hollandia' => 'NL',
        'belgium' => 'BE', 'svájc' => 'CH', 'svédország' => 'SE', 'dánia' => 'DK', 'írország' => 'IE',
    ];

    /** Пустые строки и мусорные "0" из старой базы → null. */
    public static function clean(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return $value === '' || $value === '0' ? null : $value;
    }

    /** SEO-URL для UNAS: только a-z, 0-9 и "-" (в старых URL встречаются точки). */
    public static function sefUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = trim((string) preg_replace(['~[^a-z0-9-]+~', '~-{2,}~'], ['-', '-'], strtolower(Str::ascii($url, 'hu'))), '-');

        return $url === '' ? null : $url;
    }

    public static function zip(mixed $value): ?string
    {
        return is_scalar($value) && (int) $value > 0 ? (string) (int) $value : null;
    }

    /** UNAS принимает код страны только в нижнем регистре ("HU" → "Invalid … country code"). */
    public static function countryCode(?string $country): ?string
    {
        $code = $country === null ? null : (self::COUNTRY_CODES[mb_strtolower($country)] ?? null);

        return $code === null ? null : strtolower($code);
    }

    /**
     * Структурированный адрес (közterület + jelleg + házszám + épület/lépcső/emelet/ajtó),
     * иначе — свободное поле {prefix}_address.
     *
     * @param  array<string, mixed>|object  $row
     */
    public static function street(array|object $row, string $prefix): ?string
    {
        $get = fn (string $field): ?string => self::clean(is_array($row) ? ($row["{$prefix}_{$field}"] ?? null) : ($row->{"{$prefix}_{$field}"} ?? null));
        $streetName = $get('kozterulet');

        if ($streetName !== null) {
            $parts = array_filter([$streetName, $get('kozterulet_jelleg'), $get('hazszam')]);
            $extra = array_filter([
                ($v = $get('building')) ? "{$v}. épület" : null,
                ($v = $get('staircase')) ? "{$v}. lépcsőház" : null,
                ($v = $get('floor')) ? "{$v}. emelet" : null,
                ($v = $get('door')) ? "{$v}. ajtó" : null,
            ]);

            return implode(' ', $parts).($extra === [] ? '' : ', '.implode(' ', $extra));
        }

        return $get('address');
    }

    /**
     * unserialize() с починкой длин строк: после перекодировки базы в utf8 длины s:N не совпадают с байтами.
     */
    public static function unserialize(?string $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $result = @unserialize($value, ['allowed_classes' => false]);

        if (! is_array($result)) {
            $fixed = preg_replace_callback(
                '/s:(\d+):"(.*?)";(?=[a-zN}]|$)/s',
                fn (array $m): string => 's:'.strlen($m[2]).':"'.$m[2].'";',
                $value,
            );
            $result = @unserialize((string) $fixed, ['allowed_classes' => false]);
        }

        return is_array($result) ? $result : null;
    }
}
