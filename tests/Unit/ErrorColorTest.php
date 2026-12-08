<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** R1-52: the error color is readable on the page and on cards, and the label rule cannot turn messages grey again. */
class ErrorColorTest extends TestCase
{
    private function css(): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/public/css/ern.css');
    }

    /** @return array{float, float, float} sRGB 0..1 */
    private function rgb(float $h, float $s, float $l): array
    {
        $s /= 100;
        $l /= 100;
        $a = $s * min($l, 1 - $l);
        $f = fn (int $n) => $l - $a * max(-1, min(($k = fmod($n + $h / 30, 12)) - 3, 9 - $k, 1));

        return [$f(0), $f(8), $f(4)];
    }

    private function luminance(array $hsl): float
    {
        [$r, $g, $b] = array_map(fn ($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $this->rgb(...$hsl));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private function ratio(array $one, array $two): float
    {
        $a = $this->luminance($one);
        $b = $this->luminance($two);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** @return array{float, float, float} */
    private function token(string $css, string $name): array
    {
        preg_match_all('/--'.preg_quote($name, '/').':\s*([\d.]+)\s+([\d.]+)%\s+([\d.]+)%/', $css, $all, PREG_SET_ORDER);
        $this->assertNotEmpty($all, 'token --'.$name.' not found');
        $last = end($all);

        return [(float) $last[1], (float) $last[2], (float) $last[3]];
    }

    public function test_the_error_color_has_at_least_4_5_to_1_on_the_page_and_on_cards(): void
    {
        $css = $this->css();
        $danger = $this->token($css, 'danger');
        foreach (['background', 'card', 'secondary'] as $surface) {
            $this->assertGreaterThanOrEqual(4.5, $this->ratio($danger, $this->token($css, $surface)), 'danger on '.$surface);
        }
    }

    public function test_dark_mode_uses_checked_colors(): void
    {
        $css = $this->css();
        if (preg_match('/@media\s*\(prefers-color-scheme:\s*dark\)\s*\{(.*?)\n\}/s', $css, $block)) {
            $this->assertMatchesRegularExpression('/--danger:/', $block[1], 'The dark theme must set --danger.');
            $this->assertMatchesRegularExpression('/--background:/', $block[1], 'The dark theme must set --background.');
            $this->assertGreaterThanOrEqual(4.5, $this->ratio($this->token($block[1], 'danger'), $this->token($block[1], 'background')));

            return;
        }
        $this->assertStringNotContainsString('color-scheme', $css, 'A dark theme was added: set --danger and --background for it and check the contrast (R1-52).');
        $this->assertStringNotContainsString('color-scheme', file_get_contents(dirname(__DIR__, 2).'/resources/views/layouts/site.blade.php'));
    }

    public function test_field_messages_are_not_turned_grey_by_the_label_rule(): void
    {
        $css = $this->css();
        $label = strpos($css, '.x-field > span {');
        $rule = strpos($css, '.x-field > .x-err {') ?: strpos($css, '.x-field > .x-err,');
        $this->assertNotFalse($label);
        $this->assertNotFalse($rule, 'the rule for .x-field > .x-err is missing');
        $this->assertGreaterThan($label, $rule);
        $this->assertMatchesRegularExpression('/\.x-field > \.x-err\s*\{[^}]*color:\s*hsl\(var\(--danger\)\)/', $css);
    }
}
