<?php

declare(strict_types=1);

use FinePrint\Agent;
use FinePrint\Exchange\ExportPolicy;
use FinePrint\Tests\Support\FontBuilder;
use FinePrint\Writer\Fonts\FontBook;

function fpInputDoc(): array
{
    return ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'Hello world', 'font' => 'Fixture']]]]];
}

function fpInputBytes(string $api): string
{
    return str_starts_with($api, 'font') ? FontBuilder::make() : Agent::toBytes(fpInputDoc());
}

function fpInputRead(string $api, string $input, array $options): mixed
{
    return match ($api) {
        'read' => Agent::read($input, $options),
        'unredacted' => Agent::readUnredacted($input, $options),
        'page count' => Agent::pageCount($input, null, $options),
        'extract' => Agent::extract($input, null, $options),
        'export' => Agent::export($input, 'text', $options, new ExportPolicy(['allow' => ['text']])),
        'font book' => new FontBook(['Fixture' => $input], $options),
        'font writer' => Agent::toBytes(fpInputDoc(), ['fonts' => ['Fixture' => $input]] + $options),
        'font lint' => Agent::lint(fpInputDoc(), ['fonts' => ['Fixture' => $input]] + $options),
    };
}

function fpInputAccepted(string $api, mixed $result): void
{
    if ($api === 'font lint') expect($result)->toBeArray();
    elseif ($result instanceof FontBook) expect($result)->toBeInstanceOf(FontBook::class);
    elseif (is_int($result)) expect($result)->toBe(1);
    elseif (is_string($result)) expect(str_starts_with($result, '%PDF-'))->toBeTrue();
    elseif (isset($result['ok'])) expect($result['ok'])->toBeTrue();
    else expect($result['pages'])->not->toBeEmpty();
}

function fpInputRefused(callable $read): void
{
    try {
        $result = $read();
    } catch (RuntimeException) {
        expect(true)->toBeTrue();

        return;
    }
    expect(is_array($result) && ($result['ok'] ?? null) === false)->toBeTrue();
}

dataset('pdf source APIs', ['read', 'unredacted', 'page count', 'extract', 'export', 'font book', 'font writer', 'font lint']);

it('keeps contents and local path selection distinct', function (string $api): void {
    $dir = sys_get_temp_dir().'/pdf-input-'.bin2hex(random_bytes(8));
    mkdir($dir);
    mkdir($dir.'/nested');
    $bytes = fpInputBytes($api);
    file_put_contents($dir.'/owned.bin', $bytes);
    file_put_contents($dir.'/nested/owned.bin', $bytes);
    $cwd = getcwd();
    try {
        chdir($dir.'/nested');
        fpInputAccepted($api, fpInputRead($api, $bytes, ['source' => 'bytes']));
        foreach ([$dir.'/owned.bin', 'owned.bin', '../owned.bin'] as $path) {
            fpInputRefused(fn () => fpInputRead($api, $path, ['source' => 'bytes']));
            fpInputAccepted($api, fpInputRead($api, $path, ['source' => 'path']));
            fpInputAccepted($api, fpInputRead($api, $path, []));
        }
        fpInputRefused(fn () => fpInputRead($api, $bytes, ['source' => 'path']));
        fpInputRefused(fn () => fpInputRead($api, 'absent.bin', ['source' => 'path']));
    } finally {
        chdir($cwd);
        unlink($dir.'/owned.bin');
        unlink($dir.'/nested/owned.bin');
        rmdir($dir.'/nested');
        rmdir($dir);
    }
})->with('pdf source APIs');

final class PdfSourceFtpProbe
{
    public mixed $context;
    public static int $calls = 0;

    public function url_stat(string $path, int $flags): false
    {
        self::$calls++;

        return false;
    }
}

it('never probes a scheme URL while selecting its input', function (string $api): void {
    $hadFtp = in_array('ftp', stream_get_wrappers(), true);
    if ($hadFtp) stream_wrapper_unregister('ftp');
    stream_wrapper_register('ftp', PdfSourceFtpProbe::class);
    try {
        foreach ([[], ['source' => 'bytes'], ['source' => 'path']] as $options) {
            clearstatcache();
            PdfSourceFtpProbe::$calls = 0;
            fpInputRefused(fn () => fpInputRead($api, 'ftp://example.com/owned.bin', $options));
            expect(PdfSourceFtpProbe::$calls)->toBe(0);
        }
    } finally {
        stream_wrapper_unregister('ftp');
        if ($hadFtp) stream_wrapper_restore('ftp');
    }
})->with('pdf source APIs');

it('rejects an invalid source mode before input lookup', function (mixed $mode): void {
    expect(fn () => Agent::read(fpInputBytes('read'), ['source' => $mode]))->toThrow(InvalidArgumentException::class);
    expect(fn () => new FontBook([], ['source' => $mode]))->toThrow(InvalidArgumentException::class);
})->with(['auto' => ['auto'], 'null' => [null], 'false' => [false], 'number' => [7]]);
