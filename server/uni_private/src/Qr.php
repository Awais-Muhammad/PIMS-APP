<?php
declare(strict_types=1);

namespace Uni;

/**
 * Self-contained QR Code encoder (byte mode, versions 1-15, ECC L/M/Q/H).
 * Algorithm follows the QR Code Model 2 specification (ISO/IEC 18004).
 * Used for printable attendance-station QR codes in the admin panel.
 */
final class Qr
{
    private const ECC_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24],
        [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30],
        [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24],
    ];
    private const NUM_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10],
        [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12],
        [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18],
    ];
    private const FORMAT_BITS = [1, 0, 3, 2]; // L M Q H

    private int $size;
    /** @var bool[][] */
    private array $modules;
    /** @var bool[][] */
    private array $isFunc;

    /** @return bool[][] matrix[y][x] = dark */
    public static function matrix(string $text, string $ecc = 'M'): array
    {
        $q = new self($text, ['L' => 0, 'M' => 1, 'Q' => 2, 'H' => 3][$ecc] ?? 1);
        return $q->modules;
    }

    public static function svg(string $text, int $scale = 8, int $border = 4, string $ecc = 'M'): string
    {
        $m = self::matrix($text, $ecc);
        $n = count($m);
        $dim = ($n + 2 * $border) * $scale;
        $d = '';
        for ($y = 0; $y < $n; $y++) {
            $x = 0;
            while ($x < $n) {
                if ($m[$y][$x]) {
                    $s = $x;
                    while ($x < $n && $m[$y][$x]) {
                        $x++;
                    }
                    $d .= 'M' . (($s + $border) * $scale) . ',' . (($y + $border) * $scale) . 'h' . (($x - $s) * $scale) . 'v' . $scale . 'h-' . (($x - $s) * $scale) . 'z';
                } else {
                    $x++;
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" width="' . $dim . '" height="' . $dim . '" shape-rendering="crispEdges">'
            . '<rect width="100%" height="100%" fill="#fff"/><path d="' . $d . '" fill="#000"/></svg>';
    }

    private function __construct(string $text, int $ecl)
    {
        $data = array_values(unpack('C*', $text) ?: []);
        $len = count($data);
        // find smallest version
        $ver = 0;
        for ($v = 1; $v <= 15; $v++) {
            $cc = $v <= 9 ? 8 : 16;
            if (4 + $cc + 8 * $len <= self::dataCodewords($v, $ecl) * 8) {
                $ver = $v;
                break;
            }
        }
        if ($ver === 0) {
            throw new \InvalidArgumentException('Data too long for QR encoder');
        }
        $bits = [];
        $put = function (int $val, int $n) use (&$bits) {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $put(0b0100, 4);
        $put($len, $ver <= 9 ? 8 : 16);
        foreach ($data as $b) {
            $put($b, 8);
        }
        $cap = self::dataCodewords($ver, $ecl) * 8;
        $put(0, min(4, $cap - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) {
            $put($pad, 8);
        }
        $codewords = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $codewords[] = bindec(implode('', $byte));
        }

        $this->size = $ver * 4 + 17;
        $this->modules = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->isFunc = $this->modules;
        $this->drawFunctionPatterns($ver, $ecl);
        $all = $this->addEccAndInterleave($codewords, $ver, $ecl);
        $this->drawCodewords($all);

        $best = 0;
        $minPenalty = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $this->applyMask($m);
            $this->drawFormatBits($ecl, $m);
            $p = $this->penalty();
            if ($p < $minPenalty) {
                $minPenalty = $p;
                $best = $m;
            }
            $this->applyMask($m);
        }
        $this->applyMask($best);
        $this->drawFormatBits($ecl, $best);
    }

    private static function rawModules(int $ver): int
    {
        $r = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $n = intdiv($ver, 7) + 2;
            $r -= (25 * $n - 10) * $n - 55;
            if ($ver >= 7) {
                $r -= 36;
            }
        }
        return $r;
    }

    private static function dataCodewords(int $ver, int $ecl): int
    {
        return intdiv(self::rawModules($ver), 8) - self::ECC_PER_BLOCK[$ecl][$ver] * self::NUM_BLOCKS[$ecl][$ver];
    }

    private function setFunc(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunc[$y][$x] = true;
    }

    private function drawFunctionPatterns(int $ver, int $ecl): void
    {
        $n = $this->size;
        for ($i = 0; $i < $n; $i++) {
            $this->setFunc(6, $i, $i % 2 === 0);
            $this->setFunc($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $d = max(abs($dx), abs($dy));
                    $xx = $cx + $dx;
                    $yy = $cy + $dy;
                    if ($xx >= 0 && $xx < $n && $yy >= 0 && $yy < $n) {
                        $this->setFunc($xx, $yy, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $pos = $this->alignPositions($ver);
        $na = count($pos);
        for ($i = 0; $i < $na; $i++) {
            for ($j = 0; $j < $na; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFunc($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits($ecl, 0);
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $c = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->setFunc($a, $b, $c);
                $this->setFunc($b, $a, $c);
            }
        }
    }

    private function alignPositions(int $ver): array
    {
        if ($ver === 1) {
            return [];
        }
        $na = intdiv($ver, 7) + 2;
        $step = $ver === 32 ? 26 : intdiv($ver * 8 + $na * 3 + 5, $na * 4 - 4) * 2;
        $res = [6];
        for ($p = $this->size - 7; count($res) < $na; $p -= $step) {
            array_splice($res, 1, 0, [$p]);
        }
        return $res;
    }

    private function drawFormatBits(int $ecl, int $mask): void
    {
        $n = $this->size;
        $data = (self::FORMAT_BITS[$ecl] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn(int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->setFunc(8, $i, $bit($i));
        }
        $this->setFunc(8, 7, $bit(6));
        $this->setFunc(8, 8, $bit(7));
        $this->setFunc(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunc(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->setFunc($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunc(8, $n - 15 + $i, $bit($i));
        }
        $this->setFunc(8, $n - 8, true);
    }

    private static function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    private static function rsDivisor(int $deg): array
    {
        $res = array_fill(0, $deg, 0);
        $res[$deg - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $deg; $i++) {
            for ($j = 0; $j < $deg; $j++) {
                $res[$j] = self::gfMul($res[$j], $root);
                if ($j + 1 < $deg) {
                    $res[$j] ^= $res[$j + 1];
                }
            }
            $root = self::gfMul($root, 0x02);
        }
        return $res;
    }

    private static function rsRemainder(array $data, array $div): array
    {
        $res = array_fill(0, count($div), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($res);
            $res[] = 0;
            foreach ($div as $i => $c) {
                $res[$i] ^= self::gfMul($c, $factor);
            }
        }
        return $res;
    }

    private function addEccAndInterleave(array $data, int $ver, int $ecl): array
    {
        $nb = self::NUM_BLOCKS[$ecl][$ver];
        $eccLen = self::ECC_PER_BLOCK[$ecl][$ver];
        $raw = intdiv(self::rawModules($ver), 8);
        $numShort = $nb - $raw % $nb;
        $shortLen = intdiv($raw, $nb);
        $blocks = [];
        $div = self::rsDivisor($eccLen);
        for ($i = 0, $k = 0; $i < $nb; $i++) {
            $datLen = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
            $dat = array_slice($data, $k, $datLen);
            $k += $datLen;
            $ecc = self::rsRemainder($dat, $div);
            if ($i < $numShort) {
                $dat[] = 0;
            }
            $blocks[] = array_merge($dat, $ecc);
        }
        $out = [];
        for ($i = 0; $i < count($blocks[0]); $i++) {
            foreach ($blocks as $j => $b) {
                if ($i !== $shortLen - $eccLen || $j >= $numShort) {
                    $out[] = $b[$i];
                }
            }
        }
        return $out;
    }

    private function drawCodewords(array $data): void
    {
        $n = $this->size;
        $i = 0;
        $total = count($data) * 8;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $n; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $n - 1 - $vert : $vert;
                    if (!$this->isFunc[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $m): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $inv = match ($m) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($inv && !$this->isFunc[$y][$x]) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    private function penalty(): int
    {
        $n = $this->size;
        $res = 0;
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $n; $a++) {
                $color = false;
                $run = 0;
                $hist = [0, 0, 0, 0, 0, 0, 0];
                for ($b = 0; $b < $n; $b++) {
                    $c = $pass === 0 ? $this->modules[$a][$b] : $this->modules[$b][$a];
                    if ($c === $color) {
                        $run++;
                        if ($run === 5) {
                            $res += 3;
                        } elseif ($run > 5) {
                            $res++;
                        }
                    } else {
                        $this->histAdd($run, $hist);
                        if (!$color) {
                            $res += $this->countPatterns($hist) * 40;
                        }
                        $color = $c;
                        $run = 1;
                    }
                }
                $res += $this->terminateCount($color, $run, $hist) * 40;
            }
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $this->modules[$y][$x];
                if ($c === $this->modules[$y][$x + 1] && $c === $this->modules[$y + 1][$x] && $c === $this->modules[$y + 1][$x + 1]) {
                    $res += 3;
                }
            }
        }
        $dark = 0;
        foreach ($this->modules as $row) {
            foreach ($row as $c) {
                $dark += $c ? 1 : 0;
            }
        }
        $total = $n * $n;
        $k = (int)(ceil(abs($dark * 20 - $total * 10) / $total) - 1);
        return $res + $k * 10;
    }

    private function countPatterns(array $h): int
    {
        $n = $h[1];
        $core = $n > 0 && $h[2] === $n && $h[3] === $n * 3 && $h[4] === $n && $h[5] === $n;
        return (($core && $h[0] >= $n * 4 && $h[6] >= $n) ? 1 : 0) + (($core && $h[6] >= $n * 4 && $h[0] >= $n) ? 1 : 0);
    }

    private function terminateCount(bool $color, int $run, array &$h): int
    {
        if ($color) {
            $this->histAdd($run, $h);
            $run = 0;
        }
        $run += $this->size;
        $this->histAdd($run, $h);
        return $this->countPatterns($h);
    }

    private function histAdd(int $run, array &$h): void
    {
        if ($h[0] === 0) {
            $run += $this->size;
        }
        array_pop($h);
        array_unshift($h, $run);
    }
}

/** Signed, short-lived QR payloads. */
final class QrTokens
{
    public const PREFIX_SESSION = 'UMA1';
    public const PREFIX_STATION = 'UMST1';

    private static function sign(string $secret, string $msg): string
    {
        return substr(hash_hmac('sha256', $msg, hash_hmac('sha256', $secret, Util::appKey())), 0, 32);
    }

    /** Dynamic student-attendance token: UMA1.<sessionId>.<jti>.<exp>.<sig> */
    public static function issue(int $sessionId, string $sessionSecret, string $jti, int $exp): string
    {
        $msg = $sessionId . '.' . $jti . '.' . $exp;
        return self::PREFIX_SESSION . '.' . $msg . '.' . self::sign($sessionSecret, $msg);
    }

    /** @return array{sid:int,jti:string,exp:int,sig:string,msg:string}|null */
    public static function parse(string $token): ?array
    {
        $p = explode('.', trim($token));
        if (count($p) !== 5 || $p[0] !== self::PREFIX_SESSION || !ctype_digit($p[1]) || !ctype_xdigit($p[2]) || !ctype_digit($p[3]) || !ctype_xdigit($p[4])) {
            return null;
        }
        return ['sid' => (int)$p[1], 'jti' => $p[2], 'exp' => (int)$p[3], 'sig' => $p[4], 'msg' => $p[1] . '.' . $p[2] . '.' . $p[3]];
    }

    public static function verifySignature(array $parsed, string $sessionSecret): bool
    {
        return hash_equals(self::sign($sessionSecret, $parsed['msg']), $parsed['sig']);
    }

    public static function stationPayload(string $code): string
    {
        return self::PREFIX_STATION . ':' . $code;
    }

    public static function parseStation(string $payload): ?string
    {
        $payload = trim($payload);
        if (!str_starts_with($payload, self::PREFIX_STATION . ':')) {
            return null;
        }
        $code = substr($payload, strlen(self::PREFIX_STATION) + 1);
        return preg_match('/^[a-f0-9]{32}$/', $code) ? $code : null;
    }
}
