<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// ── Config ────────────────────────────────────────────────────────────────────
const OCR_KEYS      = ['helloworld', 'K89985490488957', 'K81226711988957'];
const DEV_OWNER     = 'xalif';
const DEV_HANDLE    = '@xylon-404';
const DEV_CONTACT   = 'https://RO_CODE_X';
const RECORD_SOURCE = 'Birth and Death Registration Database';

$startTime = microtime(true);

// ── Parse Input ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $json  = json_decode(file_get_contents('php://input'), true) ?? [];
    $input = array_merge($_POST, $json);
} else {
    $input = $_GET;
}

$num  = trim($input['num']  ?? $input['ubrn'] ?? $input['udrn'] ?? '');
$date = trim($input['date'] ?? $input['dob']  ?? $input['birth_date'] ?? '');
$type = strtolower(trim($input['type'] ?? 'birth'));

if (!$num || !$date) {
    api_fail(400, 'প্যারামিটার দেওয়া হয়নি। "num" এবং "date" (YYYY-MM-DD) আবশ্যক।', $num, $date, $type, 0, $startTime);
}

// ── URL Config ────────────────────────────────────────────────────────────────
if ($type === 'death') {
    $BASE   = 'https://everify.bdris.gov.bd/UDRNVerification';
    $SEARCH = 'https://everify.bdris.gov.bd/UDRNVerification/Search';
} else {
    $BASE   = 'https://everify.bdris.gov.bd/';
    $SEARCH = 'https://everify.bdris.gov.bd/UBRNVerification/Search';
}

$ua      = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Mobile Safari/537.36';
$lastErr = 'সকল প্রচেষ্টা ব্যর্থ হয়েছে।';
$attempts = 0;

// ── Retry Loop ────────────────────────────────────────────────────────────────
for ($try = 1; $try <= 4; $try++) {
    $attempts++;
    $cookieFile = tempnam(sys_get_temp_dir(), 'bdris_');

    // 1. Load page
    $pageHtml = http_get($BASE, $cookieFile, $ua, 'https://everify.bdris.gov.bd/');
    if (!$pageHtml) {
        $lastErr = 'BDRIS পেজ লোড হয়নি।';
        @unlink($cookieFile); continue;
    }

    // 2. Extract form data
    $token      = get_token($pageHtml);
    $captchaUrl = get_captcha_url($pageHtml);
    $captchaDe  = get_captcha_de($captchaUrl);

    if (!$token || !$captchaUrl) {
        $lastErr = 'ফর্ম টোকেন বা ক্যাপচা URL পাওয়া যায়নি।';
        @unlink($cookieFile); continue;
    }

    // 3. TSPD bot challenge (browser does this mid-flow)
    http_get(
        'https://everify.bdris.gov.bd/TSPD/?type=22',
        $cookieFile, $ua,
        'https://everify.bdris.gov.bd/' .
            ($type === 'death' ? 'UDRNVerification' : 'UBRNVerification') . '/Search',
        true
    );

    // 4. Download captcha
    $imgBytes = http_get_binary($captchaUrl, $cookieFile, $ua, $BASE);
    if (!$imgBytes || strlen($imgBytes) < 100) {
        $lastErr = 'ক্যাপচা ইমেজ ডাউনলোড ব্যর্থ।';
        @unlink($cookieFile); continue;
    }

    // 5. Solve captcha
    $solved = solve_captcha($imgBytes);
    if (!$solved) {
        $lastErr = 'ক্যাপচা OCR সমাধান করা যায়নি।';
        @unlink($cookieFile); continue;
    }

    // 6. POST search (multipart/form-data)
    $resultHtml = http_post_multipart($SEARCH, [
        '__RequestVerificationToken' => $token,
        'UBRN'                       => $num,
        'BirthDate'                  => $date,
        'CaptchaDeText'              => $captchaDe,
        'CaptchaInputText'           => $solved,
    ], $cookieFile, $ua, $BASE);

    @unlink($cookieFile);

    if (!$resultHtml) { $lastErr = 'সার্চ রিকোয়েস্ট ব্যর্থ।'; continue; }

    $lo = strtolower($resultHtml);

    // 7. Captcha failed → retry
    if (str_contains($lo, 'captcha is not valid') || str_contains($lo, 'captcha verification')) {
        $lastErr = 'ক্যাপচা ভুল হয়েছে।';
        continue;
    }

    // 8. No record found
    if (
        str_contains($lo, 'no death record found') ||
        str_contains($lo, 'no record found') ||
        str_contains($lo, 'record not found') ||
        str_contains($resultHtml, 'কোনো তথ্য পাওয়া যায়নি')
    ) {
        api_fail(404, 'প্রদত্ত নম্বর বা তারিখ অনুযায়ী কোনো তথ্য পাওয়া যায়নি।', $num, $date, $type, $attempts, $startTime);
    }

    // 9. Parse
    $raw = parse_raw_table($resultHtml);
    if ($raw && count($raw) >= 3) {
        $response = build_response($raw, $num, $date, $type, $attempts, $startTime);
        http_response_code(200);
        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $lastErr = 'রেজাল্ট পার্স করা যায়নি (attempt ' . $try . ')';
}

api_fail(500, $lastErr, $num, $date, $type, $attempts, $startTime);


// ═══════════════════════════════════════════════════════════════════════════════
// RESPONSE BUILDER — produces the full structured JSON
// ═══════════════════════════════════════════════════════════════════════════════

function build_response(array $r, string $num, string $date, string $type, int $attempts, float $start): array {

    // ── Normalize values ──────────────────────────────────────────────────────
    $regDate    = $r['registration_date']   ?? '';
    $regOffice  = $r['registration_office'] ?? '';
    $issDate    = $r['issuance_date']       ?? '';
    $dob        = $r['date_of_birth']       ?? '';
    $brn        = $r['birth_registration_number'] ?? $num;
    $sex        = strtoupper($r['sex'] ?? '');
    $nameBn     = $r['name_bn']             ?? '';
    $nameEn     = strtolower($r['name_en']  ?? '');
    $placeBn    = $r['birth_place_bn']      ?? '';
    $placeEn    = strtolower($r['birth_place_en'] ?? '');
    $momBn      = $r['mother_name_bn']      ?? '';
    $momEn      = strtolower($r['mother_name_en'] ?? '');
    $momNatBn   = $r['mother_nationality_bn'] ?? '';
    $momNatEn   = ucfirst(strtolower($r['mother_nationality_en'] ?? ''));
    $dadBn      = $r['father_name_bn']      ?? '';
    $dadEn      = strtolower($r['father_name_en'] ?? '');
    $dadNatBn   = $r['father_nationality_bn'] ?? '';
    $dadNatEn   = ucfirst(strtolower($r['father_nationality_en'] ?? ''));
    $verUrl     = $r['verification_url']    ?? null;

    // ── ISO dates ─────────────────────────────────────────────────────────────
    $regDateIso  = to_iso_date($regDate);
    $issDatIso   = to_iso_date($issDate);
    $dobIso      = to_iso_date($dob) ?: $date;

    // ── Address parse ─────────────────────────────────────────────────────────
    $addr = parse_address_bn($placeBn);

    // ── Office parse ──────────────────────────────────────────────────────────
    $officeParsed = parse_office($regOffice);

    // ── all_fields array ──────────────────────────────────────────────────────
    $allFields = build_all_fields(
        $regDate, $regOffice, $issDate, $dob, $brn, $sex,
        $nameBn, $nameEn, $placeBn, $placeEn,
        $momBn, $momEn, $momNatBn, $momNatEn,
        $dadBn, $dadEn, $dadNatBn, $dadNatEn
    );

    return [
        'success' => true,
        'code'    => 200,
        'status'  => true,
        'message' => 'তথ্য সফল ভাবে পাওয়া গেছে!!',
        'data'    => [
            // ── Flat top-level fields ─────────────────────────────────────────
            'registrationDate'          => $regDate,
            'registerOfficeEnglish'     => $regOffice,
            'issuanceDate'              => $issDate,
            'dateOfBirth'               => $dob,
            'brn'                       => $brn,
            'genderEnglish'             => $sex,
            'nameBangla'                => $nameBn,
            'nameEnglish'               => $nameEn,
            'birthPlaceBangla'          => $placeBn,
            'birthPlaceEnglish'         => $placeEn,
            'motherNameBangla'          => $momBn,
            'motherNameEnglish'         => $momEn,
            'motherNationalityBangla'   => $momNatBn,
            'motherNationalityEnglish'  => $momNatEn,
            'fatherNameBangla'          => $dadBn,
            'fatherNameEnglish'         => $dadEn,
            'fatherNationalityBangla'   => $dadNatBn,
            'fatherNationalityEnglish'  => $dadNatEn,

            // ── Nested structured fields ──────────────────────────────────────
            'registration_details' => [
                'registration_date'     => $regDate,
                'registration_date_iso' => $regDateIso,
                'registration_office'   => $regOffice,
                'issuance_date'         => $issDate,
                'issuance_date_iso'     => $issDatIso,
            ],
            'birth_details' => [
                'date_of_birth'             => $dob,
                'date_of_birth_iso'         => $dobIso,
                'birth_registration_number' => $brn,
                'sex'                       => $sex,
            ],
            'person_details' => [
                'name'           => ['bn' => $nameBn, 'en' => $nameEn],
                'place_of_birth' => ['bn' => $placeBn, 'en' => $placeEn],
            ],
            'address_details' => [
                'place_of_birth'     => $addr,
                'raw_place_of_birth' => ['bn' => $placeBn, 'en' => $placeEn],
            ],
            'parents_details' => [
                'mother' => [
                    'name'        => ['bn' => $momBn, 'en' => $momEn],
                    'nationality' => ['bn' => $momNatBn, 'en' => $momNatEn],
                ],
                'father' => [
                    'name'        => ['bn' => $dadBn, 'en' => $dadEn],
                    'nationality' => ['bn' => $dadNatBn, 'en' => $dadNatEn],
                ],
            ],
            'register_office_details' => $officeParsed,
            'record_source'           => RECORD_SOURCE,
            'verification_url'        => $verUrl,
            'all_fields'              => $allFields,
        ],
        'meta' => [
            'checked_at' => date('c'),
            'attempts'   => $attempts,
            'source'     => $_SERVER['HTTP_HOST'] ?? 'api',
        ],
        'developer_info' => [
            'owner'     => DEV_OWNER,
            'developer' => DEV_HANDLE,
            'contacts'  => DEV_CONTACT,
        ],
    ];
}

// ── all_fields builder ────────────────────────────────────────────────────────
function build_all_fields(
    string $regDate, string $regOffice, string $issDate, string $dob,
    string $brn, string $sex, string $nameBn, string $nameEn,
    string $placeBn, string $placeEn, string $momBn, string $momEn,
    string $momNatBn, string $momNatEn, string $dadBn, string $dadEn,
    string $dadNatBn, string $dadNatEn
): array {
    return array_filter([
        ['label' => 'Registration Date',         'value' => $regDate],
        ['label' => 'Registration Office',        'value' => $regOffice],
        ['label' => 'Issuance Date',              'value' => $issDate],
        ['label' => 'Date of Birth',              'value' => $dob],
        ['label' => 'Birth Registration Number',  'value' => $brn],
        ['label' => 'Sex',                        'value' => $sex],
        ['label' => 'নিবন্ধিত ব্যক্তির নাম',   'value' => $nameBn],
        ['label' => 'Registered Person Name',     'value' => $nameEn],
        ['label' => 'জন্মস্থান',                'value' => $placeBn],
        ['label' => 'Place of Birth',             'value' => $placeEn],
        ['label' => 'মাতার নাম',                'value' => $momBn],
        ["label" => "Mother's Name",              'value' => $momEn],
        ['label' => 'মাতার জাতীয়তা',           'value' => $momNatBn],
        ["label" => "Mother's Nationality",       'value' => $momNatEn],
        ['label' => 'পিতার নাম',                'value' => $dadBn],
        ["label" => "Father's Name",              'value' => $dadEn],
        ['label' => 'পিতার জাতীয়তা',           'value' => $dadNatBn],
        ["label" => "Father's Nationality",       'value' => $dadNatEn],
    ], fn($f) => !empty($f['value']));
}

// ── Address parser (Bangla format) ────────────────────────────────────────────
// Input: "গ্রাম:চরশংকর,পো:বড়জোড়া উপজেলা:ঈশ্বরগঞ্জ,জেলা:ময়মনসিংহ ।"
function parse_address_bn(string $raw): array {
    $addr = [
        'village'     => null,
        'post_office' => null,
        'union'       => null,
        'upazila'     => null,
        'district'    => null,
    ];
    if (!$raw) return $addr;

    $patterns = [
        'village'     => '/গ্রাম[:\s]+([^,।]+)/u',
        'post_office' => '/পো[:\s]+([^,।\s]+)/u',
        'union'       => '/ইউনিয়ন[:\s]+([^,।]+)/u',
        'upazila'     => '/উপজেলা[:\s]+([^,।]+)/u',
        'district'    => '/জেলা[:\s]+([^,।]+)/u',
    ];

    foreach ($patterns as $key => $pat) {
        if (preg_match($pat, $raw, $m)) {
            $addr[$key] = trim($m[1]);
        }
    }
    return $addr;
}

// ── Office parser ─────────────────────────────────────────────────────────────
// Input: "MAIJBAG UNION PARISHAD"
function parse_office(string $raw): array {
    if (!$raw) return ['location' => '', 'union_or_office' => '', 'upazila' => '', 'district' => ''];

    // Known mappings — extend as needed
    $known = [
        'MAIJBAG' => ['upazila' => 'ISHWARGANJ', 'district' => 'MYMENSINGH'],
    ];

    $parts  = explode(' ', strtoupper(trim($raw)));
    $union  = $parts[0] ?? '';
    $map    = $known[$union] ?? ['upazila' => '', 'district' => ''];
    $upa    = $map['upazila'];
    $dist   = $map['district'];

    $location = implode(', ', array_filter([$union, $upa, $dist]));

    return [
        'location'       => $location,
        'union_or_office'=> $union,
        'upazila'        => $upa,
        'district'       => $dist,
    ];
}

// ── Date string → ISO 8601 (YYYY-MM-DD) ──────────────────────────────────────
// Handles: "09 January 2020", "12 October 2018", "OCTOBER 2018"
function to_iso_date(string $raw): string {
    if (!$raw) return '';
    $raw = trim($raw);
    // Try strtotime for "DD Month YYYY"
    $ts = strtotime($raw);
    if ($ts && $ts > 0) return date('Y-m-d', $ts);
    // "Month YYYY" → first of month
    $ts2 = strtotime('01 ' . $raw);
    if ($ts2 && $ts2 > 0) return date('Y-m-', $ts2) . '01';
    return '';
}

// ── API failure response ──────────────────────────────────────────────────────
function api_fail(int $code, string $msg, string $num, string $date, string $type, int $attempts, float $start): void {
    http_response_code($code);
    echo json_encode([
        'success'  => false,
        'code'     => $code,
        'status'   => false,
        'message'  => $msg,
        'num'      => $num,
        'date'     => $date,
        'type'     => $type,
        'meta'     => [
            'checked_at' => date('c'),
            'attempts'   => $attempts,
            'source'     => $_SERVER['HTTP_HOST'] ?? 'api',
        ],
        'developer_info' => [
            'owner'     => DEV_OWNER,
            'developer' => DEV_HANDLE,
            'contacts'  => DEV_CONTACT,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}


// ═══════════════════════════════════════════════════════════════════════════════
// HTTP HELPERS
// ═══════════════════════════════════════════════════════════════════════════════

function base_curl(string $cookieFile, string $ua): CurlHandle {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_COOKIEFILE     => $cookieFile,
        CURLOPT_COOKIEJAR      => $cookieFile,
    ]);
    return $ch;
}

function http_get(string $url, string $cookie, string $ua, string $ref, bool $cors = false): string|false {
    $ch = base_curl($cookie, $ua);
    curl_setopt_array($ch, [
        CURLOPT_URL        => $url,
        CURLOPT_HTTPGET    => true,
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: en-BD,en-US;q=0.9,en;q=0.8',
            'Accept-Encoding: gzip, deflate, zstd',
            'Referer: ' . $ref,
            'Upgrade-Insecure-Requests: 1',
            'Cache-Control: max-age=0',
            'Sec-Fetch-Site: same-origin',
            'Sec-Fetch-Mode: ' . ($cors ? 'cors' : 'navigate'),
            'Sec-Fetch-Dest: ' . ($cors ? 'empty' : 'document'),
            'Sec-Ch-Ua: "Not:A-Brand";v="8", "Chromium";v="156", "Google Chrome";v="156"',
            'Sec-Ch-Ua-Mobile: ?1',
            'Sec-Ch-Ua-Platform: "Android"',
            'Priority: u=0, i',
        ],
    ]);
    $r = curl_exec($ch);
    curl_close($ch);
    return $r ?: false;
}

function http_get_binary(string $url, string $cookie, string $ua, string $ref): string|false {
    $ch = base_curl($cookie, $ua);
    curl_setopt_array($ch, [
        CURLOPT_URL        => $url,
        CURLOPT_HTTPGET    => true,
        CURLOPT_HTTPHEADER => [
            'Accept: image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
            'Accept-Language: en-BD,en-US;q=0.9,en;q=0.8',
            'Referer: ' . $ref,
            'Sec-Fetch-Site: same-origin',
            'Sec-Fetch-Mode: no-cors',
            'Sec-Fetch-Dest: image',
            'Sec-Ch-Ua: "Not:A-Brand";v="8", "Chromium";v="156", "Google Chrome";v="156"',
            'Sec-Ch-Ua-Mobile: ?1',
            'Sec-Ch-Ua-Platform: "Android"',
        ],
    ]);
    $r = curl_exec($ch);
    curl_close($ch);
    return $r ?: false;
}

function http_post_multipart(string $url, array $fields, string $cookie, string $ua, string $ref): string|false {
    $ch = base_curl($cookie, $ua);
    curl_setopt_array($ch, [
        CURLOPT_URL        => $url,
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => $fields,   // array → multipart/form-data
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: en-BD,en-US;q=0.9,en;q=0.8',
            'Accept-Encoding: gzip, deflate, zstd',
            'Origin: https://everify.bdris.gov.bd',
            'Referer: ' . $ref,
            'Upgrade-Insecure-Requests: 1',
            'Cache-Control: max-age=0',
            'Sec-Fetch-Site: same-origin',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-User: ?1',
            'Sec-Fetch-Dest: document',
            'Sec-Ch-Ua: "Not:A-Brand";v="8", "Chromium";v="156", "Google Chrome";v="156"',
            'Sec-Ch-Ua-Mobile: ?1',
            'Sec-Ch-Ua-Platform: "Android"',
            'Priority: u=0, i',
        ],
    ]);
    $r = curl_exec($ch);
    curl_close($ch);
    return $r ?: false;
}


// ═══════════════════════════════════════════════════════════════════════════════
// HTML PARSERS
// ═══════════════════════════════════════════════════════════════════════════════

function get_token(string $html): string {
    if (preg_match('/<input[^>]+name="__RequestVerificationToken"[^>]+value="([^"]+)"/i', $html, $m)) return $m[1];
    if (preg_match('/<input[^>]+value="([^"]+)"[^>]+name="__RequestVerificationToken"/i', $html, $m)) return $m[1];
    return '';
}

function get_captcha_url(string $html): string {
    if (preg_match('/<img[^>]+id="CaptchaImage"[^>]+src="([^"]+)"/i', $html, $m)) $src = $m[1];
    elseif (preg_match('/<img[^>]+src="([^"]+)"[^>]+id="CaptchaImage"/i', $html, $m)) $src = $m[1];
    else return '';
    return str_starts_with($src, '/') ? 'https://everify.bdris.gov.bd' . $src : $src;
}

function get_captcha_de(string $url): string {
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $q);
    return $q['t'] ?? '';
}

// ── OCR captcha solver ────────────────────────────────────────────────────────
function solve_captcha(string $imgBytes): string {
    $b64 = base64_encode($imgBytes);
    foreach (OCR_KEYS as $key) {
        $ch = curl_init('https://api.ocr.space/parse/image');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => [
                'apikey'      => $key,
                'language'    => 'eng',
                'base64Image' => 'data:image/png;base64,' . $b64,
                'OCREngine'   => '3',
                'scale'       => 'true',
                'isTable'     => 'false',
            ],
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        if (!$resp) continue;
        $j    = json_decode($resp, true);
        $text = $j['ParsedResults'][0]['ParsedText'] ?? '';
        if (!$text) continue;
        $ans = math_eval($text);
        if ($ans !== '') return $ans;
    }
    return '';
}

function math_eval(string $raw): string {
    $c = preg_replace('/[\s=?]/', '', $raw);
    if (preg_match('/(-?\d+)([\+\-\*\/])(-?\d+)/', $c, $m)) {
        $n1 = (int)$m[1]; $op = $m[2]; $n2 = (int)$m[3];
        if ($op === '+') return (string)($n1 + $n2);
        if ($op === '-') return (string)($n1 - $n2);
        if ($op === '*') return (string)($n1 * $n2);
        if ($op === '/' && $n2 !== 0) return (string)intdiv($n1, $n2);
        return '';
    }
    if (preg_match('/=\s*(-?\d+)/', $raw, $m)) return trim($m[1]);
    if (preg_match_all('/\d+/', $raw, $m)) return end($m[0]);
    return '';
}

// ── Main HTML table parser → raw flat array ───────────────────────────────────
function parse_raw_table(string $html): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();

    $xp     = new DOMXPath($dom);
    $tables = $xp->query('//table');
    if (!$tables || $tables->length === 0) return [];

    $d = [];

    // Table 0: metadata
    if ($tables->length > 0) {
        $rows = $xp->query('.//tr', $tables->item(0));
        if ($rows->length > 2) {
            $c = row_cells($xp, $rows->item(2));
            if (count($c) >= 3) {
                $d['registration_date']   = clean($c[0]);
                $d['registration_office'] = clean($c[1]);
                $d['issuance_date']       = clean($c[2]);
            }
        }
        if ($rows->length > 4) {
            $c = row_cells($xp, $rows->item(4));
            if (count($c) >= 3) {
                $d['date_of_birth']             = clean($c[0]);
                $d['birth_registration_number'] = clean($c[1]);
                $d['sex']                       = clean($c[2]);
            }
        }
    }

    // Table 1: names & details
    if ($tables->length > 1) {
        $rows = $xp->query('.//tr', $tables->item(1));
        foreach ($rows as $row) {
            $c = row_cells($xp, $row);
            if (count($c) < 4) continue;
            [$lbn, $vbn, $len, $ven] = [clean($c[0]), clean($c[1]), clean($c[2]), clean($c[3])];

            if (mb_strpos($lbn, 'নাম') !== false && mb_strpos($lbn, 'মাতার') === false && mb_strpos($lbn, 'পিতার') === false) {
                $d['name_bn'] = $vbn; $d['name_en'] = $ven;
            } elseif (mb_strpos($lbn, 'জন্মস্থান') !== false) {
                $d['birth_place_bn'] = $vbn; $d['birth_place_en'] = $ven;
            } elseif (mb_strpos($lbn, 'মাতার নাম') !== false) {
                $d['mother_name_bn'] = $vbn; $d['mother_name_en'] = $ven;
            } elseif (mb_strpos($lbn, 'মাতার জাতীয়তা') !== false) {
                $d['mother_nationality_bn'] = $vbn; $d['mother_nationality_en'] = $ven;
            } elseif (mb_strpos($lbn, 'পিতার নাম') !== false) {
                $d['father_name_bn'] = $vbn; $d['father_name_en'] = $ven;
            } elseif (mb_strpos($lbn, 'পিতার জাতীয়তা') !== false) {
                $d['father_nationality_bn'] = $vbn; $d['father_nationality_en'] = $ven;
            }
        }
    }

    // QR verification URL
    if (preg_match('/(https:\/\/everify\.bdris\.gov\.bd\/BirthQR\/[^\s"<]+)/', $html, $m)) {
        $d['verification_url'] = html_entity_decode($m[1]);
    }

    return $d;
}

function row_cells(DOMXPath $xp, DOMElement $row): array {
    $result = [];
    foreach ($xp->query('.//td|.//th', $row) as $cell) {
        $t = trim(preg_replace('/\s+/', ' ', $cell->textContent));
        if ($t !== '') $result[] = $t;
    }
    return $result;
}

function clean(string $s): string {
    return trim(preg_replace('/\s+/', ' ', $s));
}
