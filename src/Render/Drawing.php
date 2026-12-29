<?php

declare(strict_types=1);

namespace FinePrint\Render;

use FinePrint\Budget;
use FinePrint\Exceptions\FontException;
use FinePrint\Exceptions\RefusedException;
use FinePrint\Limits;
use FinePrint\Render\Glyphs\StandardFonts;
use FinePrint\Render\Glyphs\TrueTypeGlyphs;
use FinePrint\Writer\Fonts\TrueType;
use InvalidArgumentException;

/**
 * Shapes and text straight to an image, with no PDF in between.
 *
 *     $d = new Drawing(640, 320, scale: 2.0);
 *     $box = new Path;
 *     $box->rect(40, 60, 24, 200);
 *     $d->fill($box, '#1d4ed8');
 *     $d->text('Jan 2030', 52, 280, 12, '#334155', align: 'middle');
 *     $png = $d->png();
 *
 * Coordinates are in units of your choosing with the origin at the TOP LEFT and
 * y growing DOWN, as on a screen; `scale` is device pixels per unit. The image
 * is opaque: it starts filled with `background`.
 *
 * Text is drawn in the bundled sans face (Liberation Sans, metric-compatible
 * with Arial), one glyph per character: no shaping, no right-to-left order, no
 * combining marks. {@see undrawable()} lists the characters of a string this
 * cannot draw correctly, and {@see text()} refuses them, so an image never
 * carries boxes or wrongly ordered letters in place of what was asked for.
 *
 * Bounded by {@see Limits}: `maxRenderPixels` is judged before anything is
 * allocated; `renderTimeSeconds` runs from construction; `memoryBytes` guards
 * every large allocation. A breach is a {@see RefusedException}.
 */
final class Drawing
{
    private const TOLERANCE = 0.1;

    /** Scripts written right to left, whose order one glyph per character gets wrong. */
    private const RIGHT_TO_LEFT = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFE}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}]/u';

    private const BIDI_CONTROL = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** The device size in pixels. */
    public readonly int $pixelWidth;

    public readonly int $pixelHeight;

    private readonly Budget $budget;

    private readonly Raster $raster;

    /** @var array<string, TrueTypeGlyphs> */
    private static array $glyphs = [];

    /**
     * @param  string  $background  a colour as `#rrggbb`
     * @param  Limits|array<string, int|float>|null  $limits
     *
     * @throws RefusedException
     * @throws InvalidArgumentException for a size or scale that is not a positive finite number, or a colour that is not `#rrggbb`
     */
    public function __construct(
        public readonly float $width,
        public readonly float $height,
        public readonly float $scale = 1.0,
        string $background = '#ffffff',
        Limits|array|null $limits = null,
    ) {
        foreach ([$width, $height, $scale] as $v) {
            if (! is_finite($v) || $v <= 0.0) {
                throw new InvalidArgumentException('The width, height and scale must be positive, finite numbers.');
            }
        }
        $colour = self::colour($background);
        $limits = Limits::from($limits);

        // Judge the pixel count as floats, BEFORE any int conversion or allocation.
        $w = max(1.0, round($width * $scale));
        $h = max(1.0, round($height * $scale));
        if (! is_finite($w * $h) || $w * $h > $limits->maxRenderPixels) {
            throw new RefusedException('too_many_pixels', sprintf(
                'The drawing would be %.0f x %.0f pixels, over the %d-pixel limit.',
                $w, $h, $limits->maxRenderPixels,
            ));
        }
        $this->pixelWidth = (int) $w;
        $this->pixelHeight = (int) $h;
        $this->budget = new Budget($limits->with(['timeSeconds' => $limits->renderTimeSeconds]), 'Drawing');
        $this->budget->reservePixels($this->pixelWidth * $this->pixelHeight);
        $this->raster = new Raster($this->pixelWidth, $this->pixelHeight, $this->budget);
        if ($colour !== [255, 255, 255]) {
            for ($y = 0; $y < $this->pixelHeight; $y++) {
                $this->raster->span($y, 0, $this->pixelWidth, $colour[0], $colour[1], $colour[2], 1.0, null, $this->budget);
            }
        }
    }

    /** Fill a path (nonzero winding, or even-odd) with a colour. */
    public function fill(Path $path, string $colour, float $opacity = 1.0, bool $evenOdd = false): void
    {
        $rgb = self::colour($colour);
        $r = $this->rasterizer();
        foreach ($path->devicePolygons([$this->scale, 0.0, 0.0, $this->scale, 0.0, 0.0], self::TOLERANCE) as $polygon) {
            $r->addFlat($polygon);
        }
        $this->paint($r, $rgb, $opacity, $evenOdd);
    }

    /**
     * Stroke a path.
     *
     * @param  list<float|int>  $dash  dash and gap lengths, in drawing units; empty for a solid line
     */
    public function stroke(Path $path, string $colour, float $width = 1.0, float $opacity = 1.0, array $dash = [], bool $round = false): void
    {
        $rgb = self::colour($colour);
        $s = $this->scale;
        $r = $this->rasterizer();
        Stroker::stroke(
            $path->userPolylines(self::TOLERANCE / $s),
            $width,
            $round ? Stroker::ROUND : Stroker::BUTT,
            $round ? Stroker::ROUND : Stroker::MITER,
            10.0,
            array_map(floatval(...), $dash),
            0.0,
            self::TOLERANCE / $s,
            function (array $polygon) use ($r, $s): void {
                $flat = [];
                foreach ($polygon as [$x, $y]) {
                    $flat[] = $x * $s;
                    $flat[] = $y * $s;
                }
                $r->addFlat($flat);
            },
            $this->budget,
        );
        $this->paint($r, $rgb, $opacity, false);
    }

    /**
     * One line of text with its baseline at (x, y). `rotate` turns it about that
     * point, in degrees, clockwise as it is seen.
     *
     * @param  'start'|'middle'|'end'  $align  where x falls on the line
     *
     * @throws RefusedException (`text_glyph`) for a character listed by {@see undrawable()}
     */
    public function text(string $text, float $x, float $y, float $size, string $colour, string $align = 'start', bool $bold = false, float $rotate = 0.0, float $opacity = 1.0): void
    {
        $rgb = self::colour($colour);
        $missing = self::undrawable($text, $bold);
        if ($missing !== []) {
            throw new RefusedException('text_glyph', 'The bundled font cannot draw '.self::name($missing[0]).'.');
        }
        foreach ([$x, $y, $size, $rotate] as $v) {
            if (! is_finite($v)) {
                throw new InvalidArgumentException('Text needs finite coordinates.');
            }
        }
        if ($size <= 0.0) {
            return;
        }
        $shift = match ($align) {
            'start' => 0.0,
            'middle' => -self::textWidth($text, $size, $bold) / 2,
            'end' => -self::textWidth($text, $size, $bold),
            default => throw new InvalidArgumentException('align must be "start", "middle" or "end".'),
        };
        $glyphs = self::glyphs($bold);
        $font = $glyphs->font;
        $k = $size * $this->scale / $font->unitsPerEm;
        $angle = deg2rad($rotate);
        $cos = cos($angle);
        $sin = sin($angle);
        $ox = $x * $this->scale;
        $oy = $y * $this->scale;
        if ($rotate === 0.0) {
            // The baseline on a whole pixel: every label of a row is equally sharp.
            $oy = round($oy);
        }
        $r = $this->rasterizer();
        $pen = $shift * $this->scale;
        foreach (self::characters($text) as $character) {
            $gid = $font->glyphFor(mb_ord($character, 'UTF-8'));
            try {
                $outline = $glyphs->outline($gid);
            } catch (FontException) {
                throw new RefusedException('text_glyph', 'The bundled font cannot draw '.self::name($character).'.');
            }
            // Font units are y up, the drawing is y down.
            $m = [$k * $cos, $k * $sin, $k * $sin, -$k * $cos, $ox + $pen * $cos, $oy + $pen * $sin];
            foreach (Path::flattenSubpaths($outline->subpaths, $m, self::TOLERANCE) as $polygon) {
                $r->addFlat($polygon);
            }
            $pen += $font->advance($gid) * $k;
            $this->budget->tick();
        }
        $this->paint($r, $rgb, $opacity, false);
    }

    /** The advance width of a line of text, in the units of `size`. */
    public static function textWidth(string $text, float $size, bool $bold = false): float
    {
        $font = self::glyphs($bold)->font;
        $units = 0;
        foreach (self::characters($text) as $character) {
            $units += $font->advance($font->glyphFor(mb_ord($character, 'UTF-8')));
        }

        return $units * $size / $font->unitsPerEm;
    }

    /**
     * The characters of a text that would not be drawn correctly, each once, in
     * order: those the bundled font has no glyph for, right-to-left scripts,
     * combining marks and control characters. Empty when the text can be drawn.
     * Bytes that are not UTF-8 are reported as U+FFFD.
     *
     * @return list<string>
     */
    public static function undrawable(string $text, bool $bold = false): array
    {
        $font = self::glyphs($bold)->font;
        $out = [];
        if (! mb_check_encoding($text, 'UTF-8')) {
            $out["\u{FFFD}"] = true;
            $text = mb_scrub($text, 'UTF-8');
        }
        if (preg_match_all(self::BIDI_CONTROL, $text, $found) > 0) {
            foreach ($found[0] as $character) {
                $out[$character] = true;
            }
        }
        foreach (self::characters($text) as $character) {
            if ($font->glyphFor(mb_ord($character, 'UTF-8')) === 0
                || preg_match('/[\p{M}\p{Cc}]/u', $character) === 1
                || preg_match(self::RIGHT_TO_LEFT, $character) === 1) {
                $out[$character] = true;
            }
        }

        return array_map(strval(...), array_keys($out));
    }

    /**
     * The image as PNG bytes (RGB, 8-bit).
     *
     * @throws RefusedException
     */
    public function png(): string
    {
        return PngEncoder::encode($this->pixelWidth, $this->pixelHeight, $this->raster->rows(), 3, 'none', 6, $this->budget);
    }

    /** @return array{0: int, 1: int, 2: int} [r, g, b] at device pixel (x, y), top-left origin */
    public function pixel(int $x, int $y): array
    {
        if ($x < 0 || $y < 0 || $x >= $this->pixelWidth || $y >= $this->pixelHeight) {
            throw new \OutOfRangeException('No pixel ('.$x.', '.$y.')');
        }

        return $this->raster->pixel($x, $y);
    }

    private function rasterizer(): Rasterizer
    {
        $this->budget->check();

        return new Rasterizer($this->pixelWidth, $this->pixelHeight, $this->budget);
    }

    /** @param array{0: int, 1: int, 2: int} $rgb */
    private function paint(Rasterizer $r, array $rgb, float $opacity, bool $evenOdd): void
    {
        if (! ($opacity > 0.0)) {
            return;
        }
        $opacity = min(1.0, $opacity);
        foreach ($r->spans($evenOdd) as [$y, $x, $length, $coverage]) {
            $this->raster->span($y, $x, $length, $rgb[0], $rgb[1], $rgb[2], $coverage * $opacity, null, $this->budget);
        }
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function colour(string $colour): array
    {
        if (preg_match('/\A#[0-9a-f]{6}\z/i', $colour) !== 1) {
            throw new InvalidArgumentException('A colour must be written as #rrggbb.');
        }

        return [(int) hexdec(substr($colour, 1, 2)), (int) hexdec(substr($colour, 3, 2)), (int) hexdec(substr($colour, 5, 2))];
    }

    private static function glyphs(bool $bold): TrueTypeGlyphs
    {
        $face = $bold ? 'Helvetica-Bold' : 'Helvetica';
        if (! isset(self::$glyphs[$face])) {
            $font = StandardFonts::font($face);
            if (! $font instanceof TrueType) {
                throw new RefusedException('font_missing', 'The bundled font file is missing from this installation.');
            }
            self::$glyphs[$face] = new TrueTypeGlyphs($font);
        }

        return self::$glyphs[$face];
    }

    /**
     * What is drawn for a text: tabs and line breaks as spaces, and invisible
     * format characters (a zero-width space, a soft hyphen) as nothing.
     *
     * @return list<string>
     */
    private static function characters(string $text): array
    {
        $text = (string) preg_replace(['/[\t\r\n]/', '/\p{Cf}/u'], [' ', ''], mb_scrub($text, 'UTF-8'));

        return $text === '' ? [] : mb_str_split($text, 1, 'UTF-8');
    }

    private static function name(string $character): string
    {
        return sprintf('U+%04X', mb_ord($character, 'UTF-8'));
    }
}
