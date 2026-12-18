<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The methods' logos: a plain badge with the method's name. Real bank and card logos are their owners' trademarks, so
 * the fake draws none of them.
 */
final class Logo
{
    /** Every badge's text size: badges side by side never differ in size */
    private const SIZE = 15;

    /** Characters that fit one line of the badge at that size */
    private const LINE = 11;

    /**
     * The badge of a method's name as SVG; a long name takes two lines, broken at its slash or space.
     *
     * @param string $name
     * @return string
     */
    public static function svg(string $name): string
    {
        $label = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $lines = self::lines($name);
        $text = '';
        foreach ($lines as $i => $line) {
            $y = count($lines) === 1 ? 25 : 17 + $i * 17;
            $text .= '<text x="60" y="' . $y . '" dominant-baseline="middle" text-anchor="middle">' . htmlspecialchars($line, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</text>';
        }
        $size = self::SIZE;

        return <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" width="120" height="48" viewBox="0 0 120 48" role="img" aria-label="{$label}">
              <rect x="0.5" y="0.5" width="119" height="47" rx="8" fill="#ebf1ed" stroke="#c9d0cb"/>
              <g font-family="system-ui, -apple-system, 'Segoe UI', sans-serif" font-size="{$size}" font-weight="600" fill="#131a15">{$text}</g>
            </svg>
            SVG;
    }

    /**
     * The name on one line when it fits, else on two, broken after the slash or at the space nearest its middle. A
     * long name with neither stays on one line.
     *
     * @param string $name
     * @return list<string>
     */
    private static function lines(string $name): array
    {
        $length = mb_strlen($name);
        if ($length <= self::LINE) {
            return [$name];
        }
        $best = null;
        for ($i = 1; $i < $length - 1; $i++) {
            $char = mb_substr($name, $i, 1);
            if (($char === ' ' || $char === '/') && ($best === null || abs($i - $length / 2) < abs($best - $length / 2))) {
                $best = $i;
            }
        }
        if ($best === null) {
            return [$name];
        }
        $cut = mb_substr($name, $best, 1) === '/' ? $best + 1 : $best;

        return [trim(mb_substr($name, 0, $cut)), trim(mb_substr($name, $cut))];
    }
}
