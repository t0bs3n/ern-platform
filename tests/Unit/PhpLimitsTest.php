<?php

namespace Tests\Unit;

use App\Support\PhpLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R4-38: reading PHP shorthand values and comparing them with what the platform needs. */
class PhpLimitsTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function cases(): array
    {
        return [
            'exactly enough' => ['41M', '41M', true],
            'one megabyte short' => ['40M', '41M', false],
            'gigabytes' => ['1G', '41M', true],
            'no limit' => ['-1', '256M', true],
            'memory enough' => ['256M', '256M', true],
            'memory too low' => ['128M', '256M', false],
            'plain bytes enough' => ['268435456', '256M', true],
            'plain bytes too low' => ['2097152', '41M', false],
            'kilobytes' => ['43008K', '42M', true],
            'seconds enough' => ['300', '300', true],
            'seconds too low' => ['60', '300', false],
            'empty' => ['', '300', false],
            'nonsense' => ['lots', '41M', false],
        ];
    }

    #[DataProvider('cases')]
    public function test_values_are_compared(string $value, string $needed, bool $enough): void
    {
        $this->assertSame($enough, PhpLimits::enough($value, $needed));
    }

    public function test_the_rows_name_each_setting_with_what_is_needed(): void
    {
        $rows = (new PhpLimits(['upload_max_filesize' => '2M', 'post_max_size' => '42M', 'max_input_time' => '-1', 'max_execution_time' => '0', 'memory_limit' => '-1']))->rows();

        $this->assertSame(['upload_max_filesize', 'post_max_size', 'max_input_time', 'memory_limit'], array_column($rows, 'name'));
        $this->assertSame(['41M', '42M', '300', '256M'], array_column($rows, 'needed'));
        $this->assertSame([false, true, true, true], array_column($rows, 'enough'));
    }

    public function test_a_missing_value_is_too_low(): void
    {
        $rows = (new PhpLimits([]))->rows();

        $this->assertSame([false, false, false, false], array_column($rows, 'enough'));
        $this->assertSame('unknown', $rows[0]['actual']);
    }

    public function test_zero_is_no_limit_for_post_size_and_input_time_only(): void
    {
        $rows = collect((new PhpLimits(['upload_max_filesize' => '0', 'post_max_size' => '0', 'max_input_time' => '0', 'memory_limit' => '0']))->rows())->keyBy('name');

        $this->assertTrue($rows['post_max_size']['enough']);
        $this->assertTrue($rows['max_input_time']['enough']);
        $this->assertFalse($rows['upload_max_filesize']['enough']);
        $this->assertFalse($rows['memory_limit']['enough']);
    }

    public function test_minus_one_input_time_follows_the_execution_time(): void
    {
        $short = collect((new PhpLimits(['max_input_time' => '-1', 'max_execution_time' => '30']))->rows())->keyBy('name');
        $long = collect((new PhpLimits(['max_input_time' => '-1', 'max_execution_time' => '600']))->rows())->keyBy('name');

        $this->assertFalse($short['max_input_time']['enough']);
        $this->assertSame('-1 (max_execution_time 30)', $short['max_input_time']['actual']);
        $this->assertTrue($long['max_input_time']['enough']);
    }
}
