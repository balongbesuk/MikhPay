<?php
/**
 * Encoder QR Code lokal (byte mode, ECC level M) -> PNG, tanpa GD dan
 * tanpa layanan pihak ketiga, supaya string QRIS tidak pernah keluar
 * server. Diporting ringkas dari QR Code generator library Project
 * Nayuki (MIT License, https://www.nayuki.io/page/qr-code-generator-library):
 * hanya jalur byte mode + ECC M yang dibutuhkan QRIS, versi 1-40,
 * mask dipilih otomatis dengan skor penalti standar.
 *
 * Copyright (c) Project Nayuki. (MIT License)
 * Permission is hereby granted, free of charge, to any person obtaining
 * a copy of this software and associated documentation files (the
 * "Software"), to deal in the Software without restriction, including
 * without limitation the rights to use, copy, modify, merge, publish,
 * distribute, sublicense, and/or sell copies of the Software, and to
 * permit persons to whom the Software is furnished to do so, subject to
 * the following conditions: The above copyright notice and this
 * permission notice shall be included in all copies or substantial
 * portions of the Software. The Software is provided "as is", without
 * warranty of any kind, express or implied.
 */

if (!function_exists('mikhpay_qr_png')) {
    // ECC M: codeword ECC per blok & jumlah blok, indeks = versi (0 dummy).
    function mikhpay_qr_tables() {
        return [
            [-1,10,16,26,18,24,16,18,22,22,26,30,22,22,24,24,28,28,26,26,26,26,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28],
            [-1,1,1,1,2,2,4,4,4,5,5,5,8,9,9,10,10,11,13,14,16,17,17,18,20,21,23,25,26,28,29,31,33,35,37,38,40,43,45,47,49],
        ];
    }
    function mikhpay_qr_raw_modules($ver) {
        $result = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $numalign = intdiv($ver, 7) + 2;
            $result -= (25 * $numalign - 10) * $numalign - 55;
            if ($ver >= 7) $result -= 36;
        }
        return $result;
    }
    function mikhpay_qr_data_codewords($ver) {
        list($eccPerBlock, $numBlocks) = mikhpay_qr_tables();
        return intdiv(mikhpay_qr_raw_modules($ver), 8) - $eccPerBlock[$ver] * $numBlocks[$ver];
    }
    function mikhpay_qr_rs_multiply($x, $y) {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }
    function mikhpay_qr_rs_divisor($degree) {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = mikhpay_qr_rs_multiply($result[$j], $root);
                if ($j + 1 < $degree) $result[$j] ^= $result[$j + 1];
            }
            $root = mikhpay_qr_rs_multiply($root, 0x02);
        }
        return $result;
    }
    function mikhpay_qr_rs_remainder($data, $divisor) {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) {
                $result[$i] ^= mikhpay_qr_rs_multiply($coef, $factor);
            }
        }
        return $result;
    }
    function mikhpay_qr_bit($x, $i) {
        return (($x >> $i) & 1) !== 0;
    }

    /** Matriks modul QR (array baris bool) untuk string byte mode ECC M, null bila terlalu panjang. */
    function mikhpay_qr_matrix($text) {
        $len = strlen($text);
        $version = 0;
        for ($v = 1; $v <= 40; $v++) {
            $countBits = $v <= 9 ? 8 : 16;
            if (4 + $countBits + $len * 8 <= mikhpay_qr_data_codewords($v) * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) return null;
        $size = $version * 4 + 17;
        $capacityBits = mikhpay_qr_data_codewords($version) * 8;

        // Bit stream: mode byte 0100, panjang, data, terminator, padding.
        $bits = [];
        $append = function ($val, $n) use (&$bits) {
            for ($i = $n - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1;
        };
        $append(0x4, 4);
        $append($len, $version <= 9 ? 8 : 16);
        for ($i = 0; $i < $len; $i++) $append(ord($text[$i]), 8);
        $append(0, min(4, $capacityBits - count($bits)));
        while (count($bits) % 8 !== 0) $bits[] = 0;
        for ($pad = 0xEC; count($bits) < $capacityBits; $pad ^= 0xEC ^ 0x11) {
            $append($pad, 8);
        }
        $data = array_fill(0, intdiv(count($bits), 8), 0);
        foreach ($bits as $i => $bit) $data[$i >> 3] |= $bit << (7 - ($i & 7));

        // ECC + interleave blok.
        list($eccPerBlockT, $numBlocksT) = mikhpay_qr_tables();
        $numBlocks = $numBlocksT[$version];
        $blockEccLen = $eccPerBlockT[$version];
        $rawCodewords = intdiv(mikhpay_qr_raw_modules($version), 8);
        $numShort = $numBlocks - $rawCodewords % $numBlocks;
        $shortLen = intdiv($rawCodewords, $numBlocks);
        $divisor = mikhpay_qr_rs_divisor($blockEccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $datLen = $shortLen - $blockEccLen + ($i < $numShort ? 0 : 1);
            $dat = array_slice($data, $k, $datLen);
            $k += $datLen;
            $ecc = mikhpay_qr_rs_remainder($dat, $divisor);
            if ($i < $numShort) $dat[] = 0;
            $blocks[] = array_merge($dat, $ecc);
        }
        $all = [];
        for ($i = 0; $i < count($blocks[0]); $i++) {
            foreach ($blocks as $j => $blk) {
                if ($i !== $shortLen - $blockEccLen || $j >= $numShort) $all[] = $blk[$i];
            }
        }

        $modules = [];
        $isFunc = [];
        for ($y = 0; $y < $size; $y++) {
            $modules[] = array_fill(0, $size, false);
            $isFunc[] = array_fill(0, $size, false);
        }
        $setFunc = function ($x, $y, $dark) use (&$modules, &$isFunc) {
            $modules[$y][$x] = $dark;
            $isFunc[$y][$x] = true;
        };
        for ($i = 0; $i < $size; $i++) {
            $setFunc(6, $i, $i % 2 === 0);
            $setFunc($i, 6, $i % 2 === 0);
        }
        $finder = function ($cx, $cy) use ($size, $setFunc) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $xx = $cx + $dx; $yy = $cy + $dy;
                    if ($xx >= 0 && $xx < $size && $yy >= 0 && $yy < $size) {
                        $setFunc($xx, $yy, max(abs($dx), abs($dy)) !== 2 && max(abs($dx), abs($dy)) !== 4);
                    }
                }
            }
        };
        $finder(3, 3);
        $finder($size - 4, 3);
        $finder(3, $size - 4);
        if ($version >= 2) {
            $numalign = intdiv($version, 7) + 2;
            $step = intdiv($version * 8 + $numalign * 3 + 5, $numalign * 4 - 4) * 2;
            $pos = [];
            for ($i = 0; $i < $numalign - 1; $i++) $pos[] = $size - 7 - $i * $step;
            $pos[] = 6;
            $pos = array_reverse($pos);
            foreach ($pos as $i => $x) {
                foreach ($pos as $j => $y) {
                    if (($i === 0 && $j === 0) || ($i === 0 && $j === count($pos) - 1)
                        || ($i === count($pos) - 1 && $j === 0)) continue;
                    for ($dy = -2; $dy <= 2; $dy++) {
                        for ($dx = -2; $dx <= 2; $dx++) {
                            $setFunc($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
                        }
                    }
                }
            }
        }
        $drawFormat = function ($mask) use ($size, $setFunc) {
            $dataBits = 0 << 3 | $mask; // formatbits ECC M = 0
            $rem = $dataBits;
            for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
            $bitsF = ($dataBits << 10 | $rem) ^ 0x5412;
            for ($i = 0; $i <= 5; $i++) $setFunc(8, $i, mikhpay_qr_bit($bitsF, $i));
            $setFunc(8, 7, mikhpay_qr_bit($bitsF, 6));
            $setFunc(8, 8, mikhpay_qr_bit($bitsF, 7));
            $setFunc(7, 8, mikhpay_qr_bit($bitsF, 8));
            for ($i = 9; $i < 15; $i++) $setFunc(14 - $i, 8, mikhpay_qr_bit($bitsF, $i));
            for ($i = 0; $i < 8; $i++) $setFunc($size - 1 - $i, 8, mikhpay_qr_bit($bitsF, $i));
            for ($i = 8; $i < 15; $i++) $setFunc(8, $size - 15 + $i, mikhpay_qr_bit($bitsF, $i));
            $setFunc(8, $size - 8, true);
        };
        $drawFormat(0);
        if ($version >= 7) {
            $rem = $version;
            for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            $bitsV = $version << 12 | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = mikhpay_qr_bit($bitsV, $i);
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $setFunc($a, $b, $bit);
                $setFunc($b, $a, $bit);
            }
        }
        // Codewords zigzag.
        $idx = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right <= 6) $right--;
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vert : $vert;
                    if (!$isFunc[$y][$x] && $idx < count($all) * 8) {
                        $modules[$y][$x] = mikhpay_qr_bit($all[$idx >> 3], 7 - ($idx & 7));
                        $idx++;
                    }
                }
            }
        }
        $maskPatterns = [
            function ($x, $y) { return ($x + $y) % 2; },
            function ($x, $y) { return $y % 2; },
            function ($x, $y) { return $x % 3; },
            function ($x, $y) { return ($x + $y) % 3; },
            function ($x, $y) { return (intdiv($x, 3) + intdiv($y, 2)) % 2; },
            function ($x, $y) { return $x * $y % 2 + $x * $y % 3; },
            function ($x, $y) { return ($x * $y % 2 + $x * $y % 3) % 2; },
            function ($x, $y) { return (($x + $y) % 2 + $x * $y % 3) % 2; },
        ];
        $applyMask = function ($mask) use (&$modules, $isFunc, $size, $maskPatterns) {
            for ($y = 0; $y < $size; $y++) {
                for ($x = 0; $x < $size; $x++) {
                    if (!$isFunc[$y][$x] && $maskPatterns[$mask]($x, $y) === 0) {
                        $modules[$y][$x] = !$modules[$y][$x];
                    }
                }
            }
        };
        $penalty = function () use (&$modules, $size) {
            $result = 0;
            $addHist = function ($run, &$hist) use ($size) {
                if ($hist[0] === 0) $run += $size;
                array_pop($hist);
                array_unshift($hist, $run);
            };
            $countPat = function ($hist) {
                $n = $hist[1];
                $core = $n > 0 && $hist[2] === $n && $hist[4] === $n && $hist[5] === $n && $hist[3] === $n * 3;
                return ($core && $hist[0] >= $n * 4 && $hist[6] >= $n ? 1 : 0)
                    + ($core && $hist[6] >= $n * 4 && $hist[0] >= $n ? 1 : 0);
            };
            $terminate = function ($color, $run, &$hist) use ($size, $addHist, $countPat) {
                if ($color) { $addHist($run, $hist); $run = 0; }
                $run += $size;
                $addHist($run, $hist);
                return $countPat($hist);
            };
            for ($y = 0; $y < $size; $y++) {
                $color = false; $run = 0; $hist = array_fill(0, 7, 0);
                for ($x = 0; $x < $size; $x++) {
                    if ($modules[$y][$x] === $color) {
                        $run++;
                        if ($run === 5) $result += 3; elseif ($run > 5) $result++;
                    } else {
                        $addHist($run, $hist);
                        if (!$color) $result += $countPat($hist) * 40;
                        $color = $modules[$y][$x]; $run = 1;
                    }
                }
                $result += $terminate($color, $run, $hist) * 40;
            }
            for ($x = 0; $x < $size; $x++) {
                $color = false; $run = 0; $hist = array_fill(0, 7, 0);
                for ($y = 0; $y < $size; $y++) {
                    if ($modules[$y][$x] === $color) {
                        $run++;
                        if ($run === 5) $result += 3; elseif ($run > 5) $result++;
                    } else {
                        $addHist($run, $hist);
                        if (!$color) $result += $countPat($hist) * 40;
                        $color = $modules[$y][$x]; $run = 1;
                    }
                }
                $result += $terminate($color, $run, $hist) * 40;
            }
            for ($y = 0; $y < $size - 1; $y++) {
                for ($x = 0; $x < $size - 1; $x++) {
                    if ($modules[$y][$x] === $modules[$y][$x + 1]
                        && $modules[$y][$x] === $modules[$y + 1][$x]
                        && $modules[$y][$x] === $modules[$y + 1][$x + 1]) $result += 3;
                }
            }
            $dark = 0;
            foreach ($modules as $row) foreach ($row as $cell) if ($cell) $dark++;
            $total = $size * $size;
            $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
            $result += $k * 10;
            return $result;
        };
        $bestMask = 0;
        $minPenalty = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $applyMask($m);
            $drawFormat($m);
            $p = $penalty();
            if ($p < $minPenalty) { $minPenalty = $p; $bestMask = $m; }
            $applyMask($m);
        }
        $applyMask($bestMask);
        $drawFormat($bestMask);
        return $modules;
    }

    /** PNG grayscale (tanpa GD) dari string; null bila gagal/terlalu panjang. */
    function mikhpay_qr_png($text, $scale = 10, $border = 4) {
        $modules = mikhpay_qr_matrix((string)$text);
        if ($modules === null) return null;
        $size = count($modules);
        $dim = ($size + $border * 2) * $scale;
        $raw = '';
        for ($py = 0; $py < $dim; $py++) {
            $my = intdiv($py, $scale) - $border;
            $raw .= "\0";
            for ($px = 0; $px < $dim; $px++) {
                $mx = intdiv($px, $scale) - $border;
                $dark = $mx >= 0 && $mx < $size && $my >= 0 && $my < $size && $modules[$my][$mx];
                $raw .= $dark ? "\0" : "\xFF";
            }
        }
        $chunk = function ($type, $data) {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        $ihdr = pack('NNCCCCC', $dim, $dim, 8, 0, 0, 0, 0);
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr)
            . $chunk('IDAT', gzcompress($raw, 9)) . $chunk('IEND', '');
    }
}
