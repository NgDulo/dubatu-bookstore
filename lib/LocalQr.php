<?php
// File: lib/LocalQr.php
// Bộ tự sinh mã QR nội bộ 100% bằng PHP thuần (chuẩn ISO/IEC 18004 + EMVCo QRCPS / NAPAS 247)
// KHÔNG gọi img.vietqr.io, KHÔNG gọi api.qrserver.com — đảm bảo tuyệt đối không rò rỉ dữ liệu ra bên thứ 3.

class LocalQr
{
    /**
     * Bảng ánh xạ mã ngân hàng phổ biến tại Việt Nam -> mã BIN 6 chữ số của NAPAS.
     */
    private static array $bankBins = [
        'MB'       => '970422',
        'MBBANK'   => '970422',
        'VCB'      => '970436',
        'VIETCOMBANK' => '970436',
        'TCB'      => '970407',
        'TECHCOMBANK' => '970407',
        'BIDV'     => '970418',
        'ICB'      => '970415',
        'VIETINBANK' => '970415',
        'CTG'      => '970415',
        'ACB'      => '970416',
        'VPB'      => '970432',
        'VPBANK'   => '970432',
        'TPB'      => '970423',
        'TPBANK'   => '970423',
        'AGR'      => '970405',
        'AGRIBANK' => '970405',
        'STB'      => '970403',
        'SACOMBANK'=> '970403',
        'VIB'      => '970441',
        'HDB'      => '970437',
        'MSB'      => '970426',
        'OCB'      => '970448',
        'SHB'      => '970443',
        'SEAB'     => '970440',
        'LPB'      => '970449',
        'EXB'      => '970431',
    ];

    /**
     * Chuẩn ISO/IEC 18004 — Bảng thông số ECC Level M cho phiên bản 1..12:
     * [totalCodewords, ecPerBlock, g1Blocks, g1Data, g2Blocks, g2Data, alignPositions[]]
     */
    private static array $versionTableM = [
        1  => [26,  10, 1, 16, 0, 0,  []],
        2  => [44,  16, 1, 28, 0, 0,  [6, 18]],
        3  => [70,  26, 1, 44, 0, 0,  [6, 22]],
        4  => [100, 18, 2, 32, 0, 0,  [6, 26]],
        5  => [134, 24, 2, 43, 0, 0,  [6, 30]],
        6  => [172, 16, 4, 27, 0, 0,  [6, 34]],
        7  => [196, 18, 4, 31, 0, 0,  [6, 22, 38]],
        8  => [242, 22, 2, 38, 2, 39, [6, 24, 42]],
        9  => [292, 22, 3, 36, 2, 37, [6, 26, 46]],
        10 => [346, 26, 4, 43, 1, 44, [6, 28, 50]],
        11 => [404, 30, 1, 50, 4, 51, [6, 30, 54]],
        12 => [466, 22, 6, 36, 2, 37, [6, 32, 58]],
    ];

    private static ?array $gfExp = null;
    private static ?array $gfLog = null;

    // =========================================================================
    // 1. CHUẨN HÓA CHUỖI CHUYỂN KHOẢN EMVCo QRCPS / NAPAS 247 (NỘI BỘ 100%)
    // =========================================================================

    public static function resolveBankBin(string $bankIdOrBin): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($bankIdOrBin)));
        if (preg_match('/^\d{6}$/', $clean)) {
            return $clean;
        }
        return self::$bankBins[$clean] ?? '970422'; // Mặc định MB Bank BIN 970422
    }

    private static function tlv(string $tag, string $value): string
    {
        $len = strlen($value);
        return $tag . str_pad((string)$len, 2, '0', STR_PAD_LEFT) . $value;
    }

    /**
     * Tính mã kiểm tra CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF) theo chuẩn EMVCo.
     */
    public static function crc16Ccitt(string $data): string
    {
        $crc = 0xFFFF;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= (ord($data[$i]) << 8);
            for ($b = 0; $b < 8; $b++) {
                if (($crc & 0x8000) !== 0) {
                    $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }
        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }

    /**
     * Sinh chuỗi EMVCo QRCPS / NAPAS 247 ngay tại server (KHÔNG gửi tên chủ TK hay bất kỳ thông tin nào ra bên thứ 3).
     * Ứng dụng ngân hàng Việt Nam quét mã này sẽ tự tra cứu tên tài khoản đích trực tiếp qua mạng NAPAS 247.
     */
    public static function buildNapasEmvPayload(string $bankIdOrBin, string $accountNo, int $amountVnd, string $memo): string
    {
        $bin = self::resolveBankBin($bankIdOrBin);
        $acc = preg_replace('/\s+/', '', trim($accountNo));
        $sanitizedMemo = preg_replace('/[^A-Za-z0-9 \-_]/', '', strtoupper(trim($memo)));
        if (strlen($sanitizedMemo) > 50) {
            $sanitizedMemo = substr($sanitizedMemo, 0, 50);
        }

        // Tag 38: Merchant Account Information (NAPAS 247)
        $beneficiary = self::tlv('00', $bin) . self::tlv('01', $acc);
        $merchantInfo = self::tlv('00', 'A000000727')
                      . self::tlv('01', $beneficiary)
                      . self::tlv('02', 'QRIBFTTA');

        $payload = self::tlv('00', '01');                          // Payload Format Indicator
        $payload .= self::tlv('01', $amountVnd > 0 ? '12' : '11'); // 12 = Dynamic QR, 11 = Static QR
        $payload .= self::tlv('38', $merchantInfo);                // NAPAS 247 Account Info
        $payload .= self::tlv('53', '704');                        // Currency = VND (ISO 4217)
        if ($amountVnd > 0) {
            $payload .= self::tlv('54', (string)$amountVnd);       // Transaction Amount
        }
        $payload .= self::tlv('58', 'VN');                         // Country Code
        if ($sanitizedMemo !== '') {
            $additionalData = self::tlv('08', $sanitizedMemo);     // Purpose of Transaction
            $payload .= self::tlv('62', $additionalData);
        }

        $payload .= '6304';
        $payload .= self::crc16Ccitt($payload);
        return $payload;
    }

    // =========================================================================
    // 2. BỘ MÃ HÓA MA TRẬN QR CODE CHUẨN ISO/IEC 18004 (PURE PHP — ECC LEVEL M)
    // =========================================================================

    private static function initGf(): void
    {
        if (self::$gfExp !== null) {
            return;
        }
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        self::$gfExp = $exp;
        self::$gfLog = $log;
    }

    private static function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$gfExp[self::$gfLog[$a] + self::$gfLog[$b]];
    }

    private static function rsGeneratorPoly(int $degree): array
    {
        $poly = [1];
        for ($i = 0; $i < $degree; $i++) {
            $root = self::$gfExp[$i];
            $next = array_fill(0, count($poly) + 1, 0);
            for ($j = 0; $j < count($poly); $j++) {
                $next[$j]     ^= $poly[$j];
                $next[$j + 1] ^= self::gfMul($poly[$j], $root);
            }
            $poly = $next;
        }
        return $poly;
    }

    private static function rsComputeRemainder(array $data, int $ecLen): array
    {
        $gen = self::rsGeneratorPoly($ecLen);
        $rem = array_fill(0, $ecLen, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ $rem[0];
            array_shift($rem);
            $rem[] = 0;
            if ($factor !== 0) {
                for ($j = 0; $j < $ecLen; $j++) {
                    $rem[$j] ^= self::gfMul($gen[$j + 1], $factor);
                }
            }
        }
        return $rem;
    }

    private static function selectVersion(int $byteLen): int
    {
        foreach (self::$versionTableM as $ver => $info) {
            $dataCodewords = $info[2] * $info[3] + $info[4] * $info[5];
            $ccBits = ($ver <= 9) ? 8 : 16;
            $availBits = $dataCodewords * 8 - 4 - $ccBits;
            if ($byteLen * 8 <= $availBits) {
                return $ver;
            }
        }
        throw new InvalidArgumentException("Nội dung QR vượt quá giới hạn tối đa hỗ trợ (287 bytes).");
    }

    private static function appendBits(array &$bits, int $val, int $len): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    private static function encodeCodewords(string $text, int $ver): array
    {
        self::initGf();
        $info = self::$versionTableM[$ver];
        [, $ecPerBlock, $g1Blocks, $g1Data, $g2Blocks, $g2Data] = $info;
        $totalDataCw = $g1Blocks * $g1Data + $g2Blocks * $g2Data;
        $capacityBits = $totalDataCw * 8;

        $byteLen = strlen($text);
        $ccBits  = ($ver <= 9) ? 8 : 16;

        $bits = [];
        // Byte mode indicator: 0100
        self::appendBits($bits, 0b0100, 4);
        // Character count indicator
        self::appendBits($bits, $byteLen, $ccBits);
        // Payload bytes
        for ($i = 0; $i < $byteLen; $i++) {
            self::appendBits($bits, ord($text[$i]), 8);
        }
        // Terminator (up to 4 zero bits)
        $termLen = min(4, $capacityBits - count($bits));
        self::appendBits($bits, 0, $termLen);
        // Pad to byte boundary
        while ((count($bits) % 8) !== 0) {
            $bits[] = 0;
        }
        // Convert to data bytes
        $dataCw = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $b = 0;
            for ($k = 0; $k < 8; $k++) {
                $b = ($b << 1) | $bits[$i + $k];
            }
            $dataCw[] = $b;
        }
        // Pad codewords alternating 0xEC, 0x11
        $padBytes = [0xEC, 0x11];
        $pIdx = 0;
        while (count($dataCw) < $totalDataCw) {
            $dataCw[] = $padBytes[$pIdx % 2];
            $pIdx++;
        }

        // Split into RS blocks & compute EC codewords
        $dataBlocks = [];
        $ecBlocks   = [];
        $offset     = 0;
        for ($b = 0; $b < $g1Blocks; $b++) {
            $blk = array_slice($dataCw, $offset, $g1Data);
            $offset += $g1Data;
            $dataBlocks[] = $blk;
            $ecBlocks[]   = self::rsComputeRemainder($blk, $ecPerBlock);
        }
        for ($b = 0; $b < $g2Blocks; $b++) {
            $blk = array_slice($dataCw, $offset, $g2Data);
            $offset += $g2Data;
            $dataBlocks[] = $blk;
            $ecBlocks[]   = self::rsComputeRemainder($blk, $ecPerBlock);
        }

        // Interleave data codewords, then EC codewords
        $result = [];
        $maxDataLen = max($g1Data, $g2Data);
        $numBlocks  = count($dataBlocks);
        for ($i = 0; $i < $maxDataLen; $i++) {
            for ($b = 0; $b < $numBlocks; $b++) {
                if ($i < count($dataBlocks[$b])) {
                    $result[] = $dataBlocks[$b][$i];
                }
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            for ($b = 0; $b < $numBlocks; $b++) {
                $result[] = $ecBlocks[$b][$i];
            }
        }
        return $result;
    }

    private static function setFunctionModule(array &$modules, array &$isFunc, int $r, int $c, bool $isDark): void
    {
        $modules[$r][$c] = $isDark;
        $isFunc[$r][$c]  = true;
    }

    private static function drawFinderPattern(array &$modules, array &$isFunc, int $size, int $centerR, int $centerC): void
    {
        for ($dr = -4; $dr <= 4; $dr++) {
            for ($dc = -4; $dc <= 4; $dc++) {
                $r = $centerR + $dr;
                $c = $centerC + $dc;
                if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) {
                    continue;
                }
                $dist = max(abs($dr), abs($dc));
                $isDark = ($dist !== 2 && $dist !== 4);
                self::setFunctionModule($modules, $isFunc, $r, $c, $isDark);
            }
        }
    }

    private static function drawAlignmentPattern(array &$modules, array &$isFunc, int $centerR, int $centerC): void
    {
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $dist = max(abs($dr), abs($dc));
                self::setFunctionModule($modules, $isFunc, $centerR + $dr, $centerC + $dc, $dist !== 1);
            }
        }
    }

    private static function drawFormatBits(array &$modules, array &$isFunc, int $size, int $mask): void
    {
        // ECC Level M = 0b00
        $data = (0b00 << 3) | $mask;
        $rem  = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        // Top-left copy (MSB = bit 14 -> LSB = bit 0)
        for ($i = 0; $i <= 5; $i++) {
            self::setFunctionModule($modules, $isFunc, 8, $i, (($bits >> (14 - $i)) & 1) !== 0);
        }
        self::setFunctionModule($modules, $isFunc, 8, 7, (($bits >> 8) & 1) !== 0);
        self::setFunctionModule($modules, $isFunc, 8, 8, (($bits >> 7) & 1) !== 0);
        self::setFunctionModule($modules, $isFunc, 7, 8, (($bits >> 6) & 1) !== 0);
        for ($i = 0; $i <= 5; $i++) {
            self::setFunctionModule($modules, $isFunc, 5 - $i, 8, (($bits >> (5 - $i)) & 1) !== 0);
        }

        // Bottom-left & Top-right copy
        for ($i = 0; $i < 7; $i++) {
            self::setFunctionModule($modules, $isFunc, $size - 1 - $i, 8, (($bits >> (14 - $i)) & 1) !== 0);
        }
        for ($i = 0; $i < 8; $i++) {
            self::setFunctionModule($modules, $isFunc, 8, $size - 8 + $i, (($bits >> (7 - $i)) & 1) !== 0);
        }
        // Dark module
        self::setFunctionModule($modules, $isFunc, $size - 8, 8, true);
    }

    private static function drawVersionBits(array &$modules, array &$isFunc, int $size, int $ver): void
    {
        if ($ver < 7) {
            return;
        }
        $rem = $ver;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 11) & 1) * 0x1F25);
        }
        $bits = ($ver << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $isDark = (($bits >> $i) & 1) !== 0;
            $a = $size - 11 + ($i % 3);
            $b = intdiv($i, 3);
            self::setFunctionModule($modules, $isFunc, $a, $b, $isDark);
            self::setFunctionModule($modules, $isFunc, $b, $a, $isDark);
        }
    }

    private static function applyMask(array $baseModules, array $isFunc, int $size, int $mask): array
    {
        $m = $baseModules;
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($isFunc[$r][$c]) {
                    continue;
                }
                $invert = false;
                switch ($mask) {
                    case 0: $invert = (($r + $c) % 2) === 0; break;
                    case 1: $invert = ($r % 2) === 0; break;
                    case 2: $invert = ($c % 3) === 0; break;
                    case 3: $invert = (($r + $c) % 3) === 0; break;
                    case 4: $invert = ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0; break;
                    case 5: $invert = ((($r * $c) % 2) + (($r * $c) % 3)) === 0; break;
                    case 6: $invert = (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0; break;
                    case 7: $invert = (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0; break;
                }
                if ($invert) {
                    $m[$r][$c] = !$m[$r][$c];
                }
            }
        }
        return $m;
    }

    private static function computePenalty(array $m, int $size): int
    {
        $penalty = 0;
        // Rule 1: Runs of >= 5 same-colored modules in row/col
        for ($r = 0; $r < $size; $r++) {
            $runColor = $m[$r][0];
            $runLen = 1;
            for ($c = 1; $c < $size; $c++) {
                if ($m[$r][$c] === $runColor) {
                    $runLen++;
                    if ($runLen === 5) $penalty += 3;
                    elseif ($runLen > 5) $penalty += 1;
                } else {
                    $runColor = $m[$r][$c];
                    $runLen = 1;
                }
            }
        }
        for ($c = 0; $c < $size; $c++) {
            $runColor = $m[0][$c];
            $runLen = 1;
            for ($r = 1; $r < $size; $r++) {
                if ($m[$r][$c] === $runColor) {
                    $runLen++;
                    if ($runLen === 5) $penalty += 3;
                    elseif ($runLen > 5) $penalty += 1;
                } else {
                    $runColor = $m[$r][$c];
                    $runLen = 1;
                }
            }
        }
        // Rule 2: 2x2 blocks of same color
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                $col = $m[$r][$c];
                if ($col === $m[$r][$c + 1] && $col === $m[$r + 1][$c] && $col === $m[$r + 1][$c + 1]) {
                    $penalty += 3;
                }
            }
        }
        // Rule 3: Finder-like 1:1:3:1:1 patterns (10111010000 or 00001011101)
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c <= $size - 11; $c++) {
                if (
                    ($m[$r][$c] && !$m[$r][$c+1] && $m[$r][$c+2] && $m[$r][$c+3] && $m[$r][$c+4] && !$m[$r][$c+5] && $m[$r][$c+6] && !$m[$r][$c+7] && !$m[$r][$c+8] && !$m[$r][$c+9] && !$m[$r][$c+10]) ||
                    (!$m[$r][$c] && !$m[$r][$c+1] && !$m[$r][$c+2] && !$m[$r][$c+3] && $m[$r][$c+4] && !$m[$r][$c+5] && $m[$r][$c+6] && $m[$r][$c+7] && $m[$r][$c+8] && !$m[$r][$c+9] && $m[$r][$c+10])
                ) {
                    $penalty += 40;
                }
            }
        }
        for ($c = 0; $c < $size; $c++) {
            for ($r = 0; $r <= $size - 11; $r++) {
                if (
                    ($m[$r][$c] && !$m[$r+1][$c] && $m[$r+2][$c] && $m[$r+3][$c] && $m[$r+4][$c] && !$m[$r+5][$c] && $m[$r+6][$c] && !$m[$r+7][$c] && !$m[$r+8][$c] && !$m[$r+9][$c] && !$m[$r+10][$c]) ||
                    (!$m[$r][$c] && !$m[$r+1][$c] && !$m[$r+2][$c] && !$m[$r+3][$c] && $m[$r+4][$c] && !$m[$r+5][$c] && $m[$r+6][$c] && $m[$r+7][$c] && $m[$r+8][$c] && !$m[$r+9][$c] && $m[$r+10][$c])
                ) {
                    $penalty += 40;
                }
            }
        }
        // Rule 4: Dark/light balance
        $darkCount = 0;
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($m[$r][$c]) $darkCount++;
            }
        }
        $total = $size * $size;
        $k = intdiv(abs($darkCount * 20 - $total * 10) + $total - 1, $total) - 1;
        if ($k > 0) {
            $penalty += $k * 10;
        }
        return $penalty;
    }

    /**
     * Mã hóa chuỗi bất kỳ thành ma trận boolean 2D (true = module đen, false = trắng).
     */
    public static function encodeMatrix(string $text): array
    {
        $ver  = self::selectVersion(strlen($text));
        $size = 17 + 4 * $ver;
        $codewords = self::encodeCodewords($text, $ver);

        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $isFunc  = array_fill(0, $size, array_fill(0, $size, false));

        // 1. Timing patterns
        for ($i = 0; $i < $size; $i++) {
            self::setFunctionModule($modules, $isFunc, 6, $i, ($i % 2) === 0);
            self::setFunctionModule($modules, $isFunc, $i, 6, ($i % 2) === 0);
        }

        // 2. Finder patterns (Top-Left, Top-Right, Bottom-Left)
        self::drawFinderPattern($modules, $isFunc, $size, 3, 3);
        self::drawFinderPattern($modules, $isFunc, $size, 3, $size - 4);
        self::drawFinderPattern($modules, $isFunc, $size, $size - 4, 3);

        // 3. Alignment patterns
        $align = self::$versionTableM[$ver][6];
        $numAlign = count($align);
        for ($i = 0; $i < $numAlign; $i++) {
            for ($j = 0; $j < $numAlign; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $numAlign - 1) || ($i === $numAlign - 1 && $j === 0)) {
                    continue;
                }
                self::drawAlignmentPattern($modules, $isFunc, $align[$i], $align[$j]);
            }
        }

        // 4. Reserve Format & Version areas
        self::drawFormatBits($modules, $isFunc, $size, 0);
        self::drawVersionBits($modules, $isFunc, $size, $ver);

        // 5. Place data + EC bits in zigzag
        $bitIndex = 0;
        $totalBits = count($codewords) * 8;
        $upward = true;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                $r = $upward ? ($size - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $c = $right - $j;
                    if (!$isFunc[$r][$c]) {
                        $dark = false;
                        if ($bitIndex < $totalBits) {
                            $dark = (($codewords[$bitIndex >> 3] >> (7 - ($bitIndex & 7))) & 1) !== 0;
                            $bitIndex++;
                        }
                        $modules[$r][$c] = $dark;
                    }
                }
            }
            $upward = !$upward;
        }

        // 6. Pick optimal mask (0..7)
        $bestMask = 0;
        $bestMatrix = null;
        $minPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = self::applyMask($modules, $isFunc, $size, $mask);
            $dummyFunc = $isFunc;
            self::drawFormatBits($candidate, $dummyFunc, $size, $mask);
            $pen = self::computePenalty($candidate, $size);
            if ($pen < $minPenalty) {
                $minPenalty = $pen;
                $bestMask = $mask;
                $bestMatrix = $candidate;
            }
        }

        return $bestMatrix;
    }

    /**
     * Xuất trực tiếp ảnh vector SVG sắc nét (có vùng đệm quiet zone chuẩn 4 module).
     */
    public static function renderSvg(string $text, int $quietZone = 4, string $fgColor = '#1F1D1A', string $bgColor = '#FFFFFF'): string
    {
        $matrix = self::encodeMatrix($text);
        $size   = count($matrix);
        $dim    = $size + 2 * $quietZone;

        $paths = [];
        for ($r = 0; $r < $size; $r++) {
            $c = 0;
            while ($c < $size) {
                if (!$matrix[$r][$c]) {
                    $c++;
                    continue;
                }
                $start = $c;
                while ($c < $size && $matrix[$r][$c]) {
                    $c++;
                }
                $runLen = $c - $start;
                $x = $start + $quietZone;
                $y = $r + $quietZone;
                $paths[] = "M{$x},{$y}h{$runLen}v1h-{$runLen}z";
            }
        }

        $d = implode('', $paths);
        return '<?xml version="1.0" encoding="UTF-8"?>'
             . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" width="300" height="300" shape-rendering="crispEdges">'
             . '<rect width="100%" height="100%" fill="' . htmlspecialchars($bgColor, ENT_QUOTES) . '"/>'
             . '<path fill="' . htmlspecialchars($fgColor, ENT_QUOTES) . '" d="' . $d . '"/>'
             . '</svg>';
    }
}
