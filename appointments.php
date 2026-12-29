<?php
require_once __DIR__ . '/db.php';
if (file_exists(__DIR__ . '/ai_secrets.php')) {
    require_once __DIR__ . '/ai_secrets.php';
}
if (file_exists(__DIR__ . '/ai_config.php')) {
    require_once __DIR__ . '/ai_config.php';
}

function hira_match_keyword($text, $kw) {
    if (preg_match('/^[a-z0-9\s]+$/i', $kw)) {
        return preg_match('/\b' . preg_quote($kw, '/') . '\b/i', $text) === 1;
    }
    if (function_exists('mb_stripos')) {
        return mb_stripos($text, $kw, 0, 'UTF-8') !== false;
    }
    return stripos($text, $kw) !== false;
}

// Call Google Gemini API if an API key is configured in ai_secrets.php / environment
function hira_call_gemini($symptom, $departments, $api_key = '', $model = 'gemini-2.5-flash') {
    $api_key = trim((string) $api_key);
    if ($api_key === '' || $api_key === 'PASTE_NEW_GEMINI_API_KEY_HERE' || !function_exists('curl_init')) {
        return null;
    }

    $model = trim((string) $model) !== '' ? trim((string) $model) : 'gemini-2.5-flash';
    $dept_list = implode(', ', $departments);
    $prompt = "You are HIRA AI, a medical triage assistant for HIRA General Hospital. "
            . "A patient described these symptoms (may be in English, Banglish, or Bengali): \"$symptom\". "
            . "Choose the single best matching department strictly from this list: [$dept_list]. "
            . "Return ONLY valid JSON with keys: "
            . "\"department\" (string from list), "
            . "\"urgent\" (boolean, true if emergency signs like chest pain, breathing trouble, stroke, severe bleeding), "
            . "\"reason\" (1-2 clear sentences explaining why this department fits), "
            . "\"advice\" (1 short safe first-aid or next-step tip, reminding to see a doctor).";

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode($api_key);
    $payload = json_encode([
        'contents' => [
            ['parts' => [['text' => $prompt]]]
        ],
        'generationConfig' => [
            'temperature' => 0.2,
            'responseMimeType' => 'application/json'
        ]
    ]);

    $ch = curl_init($url);
    if (!$ch) {
        return null;
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_TIMEOUT, 6);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);

    $response = curl_exec($ch);
    $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!$response || $http_code !== 200) {
        return null;
    }

    $decoded = json_decode($response, true);
    $raw_text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
    if ($raw_text === '') {
        return null;
    }

    $ai_json = json_decode($raw_text, true);
    if (!is_array($ai_json) || empty($ai_json['department'])) {
        return null;
    }

    $dept = trim((string) $ai_json['department']);
    if (!in_array($dept, $departments, true)) {
        $dept = 'Medicine';
    }

    return [
        'engine'     => 'gemini_ai',
        'department' => $dept,
        'urgent'     => !empty($ai_json['urgent']),
        'reason'     => trim((string) ($ai_json['reason'] ?? '')),
        'advice'     => trim((string) ($ai_json['advice'] ?? ''))
    ];
}

// OCR lab slip / prescription image with Gemini Vision (safe fallback on InfinityFree)
function hira_ocr_lab_slip($image_base64, $mime_type, $catalog, $api_key = '', $model = 'gemini-2.5-flash') {
    $codes_out = [];
    $catalog_map = [];
    foreach ($catalog as $item) {
        $code = trim((string) ($item['code'] ?? ''));
        if ($code !== '') {
            $catalog_map[strtoupper($code)] = $code;
        }
    }

    $api_key = trim((string) $api_key);
    $image_base64 = trim((string) $image_base64);
    if ($api_key !== '' && $api_key !== 'PASTE_NEW_GEMINI_API_KEY_HERE' && $image_base64 !== '' && function_exists('curl_init')) {
        $model = trim((string) $model) !== '' ? trim((string) $model) : 'gemini-2.5-flash';
        $mime_type = preg_match('/^[a-z0-9\-\/]+$/i', (string) $mime_type) ? $mime_type : 'image/jpeg';
        $cat_summary = json_encode(array_slice($catalog, 0, 40), JSON_UNESCAPED_UNICODE);

        $prompt = "Read this medical lab slip or prescription image. Match requested lab tests strictly to the catalog below: "
                . $cat_summary
                . " Return ONLY JSON: {\"codes\": [\"CODE-1\", \"CODE-2\"]}.";

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode($api_key);
        $payload = json_encode([
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $mime_type, 'data' => $image_base64]]
                ]
            ]],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json'
            ]
        ]);

        $ch = curl_init($url);
        if ($ch) {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);

            $response = curl_exec($ch);
            $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response && $http_code === 200) {
                $decoded = json_decode($response, true);
                $raw_text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
                $ai_json = json_decode($raw_text, true);
                if (is_array($ai_json) && !empty($ai_json['codes']) && is_array($ai_json['codes'])) {
                    foreach ($ai_json['codes'] as $c) {
                        $up = strtoupper(trim((string) $c));
                        if (isset($catalog_map[$up])) {
                            $codes_out[] = $catalog_map[$up];
                        }
                    }
                }
            }
        }
    }

    return [
        'ok'    => true,
        'codes' => array_values(array_unique($codes_out))
    ];
}

// Built-in English / Banglish / Bengali rule engine used as instant fallback
function hira_rule_analyzer($symptom) {
    $rules = [
        [
            'dept' => 'Cardiology',
            'urgent' => true,
            'keywords' => [
                'chest pain', 'heart', 'palpitation', 'shortness of breath', 'breathing',
                'high blood pressure', 'blood pressure', 'bp', 'buk batha', 'buk betha',
                'buke betha', 'buke batha', 'buker betha', 'shaskosto', 'shash kosto',
                'বুকে ব্যথা', 'বুক ব্যথা', 'শ্বাসকষ্ট', 'হার্ট', 'প্রেসার', 'হৃদরোগ'
            ],
            'reason' => 'Chest pain, palpitations, shortness of breath, or blood pressure issues require prompt consultation with a Cardiologist.',
            'advice' => 'Sit upright, rest calmly, and visit the hospital emergency unit immediately if chest pain or breathlessness persists.'
        ],
        [
            'dept' => 'Neurology',
            'urgent' => false,
            'keywords' => [
                'headache', 'migraine', 'dizziness', 'seizure', 'numbness', 'paralysis',
                'stroke', 'nerve', 'matha batha', 'matha betha', 'matha ghora', 'matha ghura',
                'মাথা ব্যথা', 'মাথাব্যথা', 'মাথা ঘোরা', 'মাইগ্রেন', 'খিঁচুনি', 'স্ট্রোক'
            ],
            'reason' => 'Severe headaches, dizziness, numbness, or nerve-related symptoms should be evaluated by a Neurology specialist.',
            'advice' => 'Rest in a quiet room, stay hydrated, and seek urgent care if weakness, slurred speech, or fainting occurs.'
        ],
        [
            'dept' => 'Orthopedics',
            'urgent' => false,
            'keywords' => [
                'bone', 'joint', 'back pain', 'knee', 'fracture', 'neck pain', 'shoulder',
                'muscle', 'komor batha', 'komor betha', 'hatu batha', 'hatu betha', 'har batha',
                'কোমর ব্যথা', 'হাঁটু ব্যথা', 'হাড় ব্যথা', 'জয়েন্ট ব্যথা', 'ঘাড় ব্যথা'
            ],
            'reason' => 'Bone, joint, back, neck, or knee pain is best treated by an Orthopedics specialist.',
            'advice' => 'Avoid heavy lifting or sudden movement until a specialist examines the affected joint or bone.'
        ],
        [
            'dept' => 'Gynecology',
            'urgent' => false,
            'keywords' => [
                'pregnancy', 'pregnant', 'period', 'menstrual', 'pcos', 'gyne', 'female',
                'masik', 'mashik', 'গর্ভাবস্থা', 'পিরিয়ড', 'মাসিক', 'গাইনি'
            ],
            'reason' => 'Pregnancy care or gynecological concerns require consultation with a Gynecology & Obstetrics specialist.',
            'advice' => 'Keep track of your cycle dates and any recent reports to share during your consultation.'
        ],
        [
            'dept' => 'Pediatrics',
            'urgent' => false,
            'keywords' => [
                'child', 'baby', 'kid', 'infant', 'newborn', 'baccha', 'shishu',
                'বাচ্চা', 'শিশু', 'নবজাতক'
            ],
            'reason' => 'Health concerns in infants or children should be evaluated by a Pediatrician.',
            'advice' => 'Monitor temperature and fluid intake closely and bring immunization records if available.'
        ],
        [
            'dept' => 'ENT',
            'urgent' => false,
            'keywords' => [
                'ear', 'nose', 'throat', 'tonsil', 'sinus', 'hearing', 'kan', 'nak',
                'gola batha', 'gola betha', 'গলা ব্যথা', 'টনসিল', 'কান', 'নাক', 'সাইনাস'
            ],
            'reason' => 'Ear, nose, throat, sinus, or tonsil issues should be checked by an ENT specialist.',
            'advice' => 'Warm saltwater gargles may soothe throat irritation while waiting for your appointment.'
        ],
        [
            'dept' => 'Dermatology',
            'urgent' => false,
            'keywords' => [
                'skin', 'rash', 'allergy', 'itch', 'itching', 'acne', 'hair fall', 'fungal',
                'chulkani', 'elergy', 'চুলকানি', 'এলার্জি', 'অ্যালার্জি', 'ব্রণ', 'চুল পড়া', 'চর্ম'
            ],
            'reason' => 'Skin rashes, allergies, itching, acne, or hair fall require a Dermatologist.',
            'advice' => 'Avoid scratching or applying unprescribed steroid creams before seeing the specialist.'
        ],
        [
            'dept' => 'Ophthalmology',
            'urgent' => false,
            'keywords' => [
                'eye', 'vision', 'blur', 'red eye', 'chokh', 'চোখ', 'চোখে', 'ঝাপসা'
            ],
            'reason' => 'Redness, eye pain, watering, or blurred vision should be examined by an Eye (Ophthalmology) specialist.',
            'advice' => 'Avoid rubbing your eyes or wearing contact lenses until evaluated by an eye doctor.'
        ],
        [
            'dept' => 'Dental',
            'urgent' => false,
            'keywords' => [
                'tooth', 'teeth', 'toothache', 'gum', 'dental', 'dat batha', 'dant batha',
                'dat betha', 'দাঁত ব্যথা', 'দাঁতে ব্যথা', 'মাড়ি'
            ],
            'reason' => 'Toothache or gum problems require treatment from a Dental specialist.',
            'advice' => 'Rinse gently with warm salt water and avoid very hot, cold, or sugary foods.'
        ],
        [
            'dept' => 'Gastroenterology',
            'urgent' => false,
            'keywords' => [
                'gastric', 'acidity', 'ulcer', 'liver', 'jaundice', 'constipation', 'gas',
                'pet batha', 'pet betha', 'pet kharap', 'গ্যাস্ট্রিক', 'পেট ব্যথা', 'জন্ডিস', 'লিভার'
            ],
            'reason' => 'Persistent gastric acidity, abdominal pain, or digestive issues should be checked by a Gastroenterology or Medicine specialist.',
            'advice' => 'Drink clean water, eat light meals, and avoid spicy or oily food until your visit.'
        ],
        [
            'dept' => 'Medicine',
            'urgent' => false,
            'keywords' => [
                'fever', 'cold', 'cough', 'flu', 'weakness', 'stomach', 'diarrhea',
                'vomiting', 'diabetes', 'typhoid', 'dengue', 'jor', 'jwor', 'kashi',
                'sordi', 'bomi', 'durbol', 'জ্বর', 'সর্দি', 'কাশি', 'দুর্বলতা', 'বমি', 'ডায়রিয়া'
            ],
            'reason' => 'Fever, cold, cough, weakness, or general infections are best evaluated first by a Medicine specialist.',
            'advice' => 'Stay hydrated with ORS or water and monitor your temperature before your consultation.'
        ]
    ];

    $best_score = 0;
    $matched_dept = 'Medicine';
    $reason = 'Based on your symptoms, consulting a General Medicine specialist is the best first step for accurate diagnosis and treatment.';
    $advice = 'Keep note of when your symptoms started and any medications you have already taken.';
    $urgent = false;

    foreach ($rules as $rule) {
        $score = 0;
        foreach ($rule['keywords'] as $kw) {
            if (hira_match_keyword($symptom, $kw)) {
                $score++;
            }
        }
        if ($score > $best_score) {
            $best_score = $score;
            $matched_dept = $rule['dept'];
            $reason = $rule['reason'];
            $advice = $rule['advice'];
            $urgent = $rule['urgent'];
        }
    }

    return [
        'engine'     => 'hira_rules',
        'department' => $matched_dept,
        'urgent'     => $urgent,
        'reason'     => $reason,
        'advice'     => $advice
    ];
}

// Main function to analyze symptoms and suggest matching doctors from DB (strictly matching department)
function hira_ai_analyze($conn, $symptom, $gemini_key = '', $gemini_model = '') {
    $departments = [
        'Medicine', 'Cardiology', 'Neurology', 'Orthopedics', 'Gynecology',
        'Pediatrics', 'Dermatology', 'ENT', 'General Surgery', 'Gastroenterology',
        'Ophthalmology', 'Urology', 'Psychiatry', 'Dental'
    ];

    if ($gemini_key === '' && defined('GEMINI_API_KEY')) {
        $gemini_key = GEMINI_API_KEY;
    }
    if ($gemini_model === '' && defined('GEMINI_MODEL')) {
        $gemini_model = GEMINI_MODEL;
    }

    $result = hira_call_gemini($symptom, $departments, $gemini_key, $gemini_model);
    if (!$result) {
        $result = hira_rule_analyzer($symptom);
    }

    $dept = $result['department'];
    $doctors = [];

    if ($conn instanceof mysqli) {
        $cols = [];
        $col_res = @mysqli_query($conn, "SHOW COLUMNS FROM doctors");
        while ($col_res && ($c = mysqli_fetch_assoc($col_res))) {
            $cols[] = strtolower((string) ($c['Field'] ?? ''));
        }
        if ($col_res) {
            mysqli_free_result($col_res);
        }

        $dept_col = in_array('department', $cols, true) ? 'department' : (in_array('specialization', $cols, true) ? 'specialization' : '');
        $has_status = in_array('status', $cols, true);
        $like_dept = '%' . $dept . '%';

        if ($dept_col !== '') {
            // 1) Strict match: same department + Available
            $sql = $has_status
                ? "SELECT * FROM doctors WHERE `{$dept_col}` LIKE ? AND (status IS NULL OR status = '' OR status = 'Available') LIMIT 6"
                : "SELECT * FROM doctors WHERE `{$dept_col}` LIKE ? LIMIT 6";
            $stmt = @mysqli_prepare($conn, $sql);
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, "s", $like_dept);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);
                while ($res && ($row = mysqli_fetch_assoc($res))) {
                    $doctors[] = $row;
                }
                mysqli_stmt_close($stmt);
            }

            // 2) Same department regardless of status (so we never mix other departments)
            if (empty($doctors) && $has_status) {
                $stmt2 = @mysqli_prepare($conn, "SELECT * FROM doctors WHERE `{$dept_col}` LIKE ? LIMIT 6");
                if ($stmt2) {
                    mysqli_stmt_bind_param($stmt2, "s", $like_dept);
                    mysqli_stmt_execute($stmt2);
                    $res2 = mysqli_stmt_get_result($stmt2);
                    while ($res2 && ($row = mysqli_fetch_assoc($res2))) {
                        $doctors[] = $row;
                    }
                    mysqli_stmt_close($stmt2);
                }
            }
        }
    }

    if (empty($doctors)) {
        $doctors = [
            [
                'id' => 0,
                'name' => $dept . ' Specialist (No doctor in DB)',
                'department' => $dept,
                'qualification' => 'Please add doctor in DB',
                'available_days' => '-',
                'time_slots' => '-',
                'consultation_fee' => '0'
            ]
        ];
    }

    $result['doctors'] = $doctors;
    return $result;
}

// If called directly as a JSON API endpoint (e.g. from fetch() in JS)
if (basename($_SERVER['PHP_SELF'] ?? '') === 'ai_api.php') {
    header('Content-Type: application/json; charset=utf-8');

    $raw_body = file_get_contents('php://input');
    $json_input = json_decode($raw_body, true);
    if (!is_array($json_input)) {
        $json_input = [];
    }

    $key = defined('GEMINI_API_KEY') ? GEMINI_API_KEY : ($GEMINI_API_KEY ?? '');
    $model = defined('GEMINI_MODEL') ? GEMINI_MODEL : ($GEMINI_MODEL ?? 'gemini-2.5-flash');

    if (($json_input['action'] ?? $_POST['action'] ?? '') === 'ocr_lab_slip') {
        $imgB64  = (string) ($json_input['image_base64'] ?? '');
        $mime    = (string) ($json_input['mime_type'] ?? 'image/jpeg');
        $catalog = is_array($json_input['catalog'] ?? null) ? $json_input['catalog'] : [];
        echo json_encode(hira_ocr_lab_slip($imgB64, $mime, $catalog, $key, $model), JSON_UNESCAPED_UNICODE);
        exit;
    }

    $symptom = trim((string) ($json_input['symptom'] ?? $_POST['symptom'] ?? $_GET['symptom'] ?? ''));

    if ($symptom === '') {
        echo json_encode([
            'ok' => false,
            'error' => 'Please enter your symptoms.'
        ]);
        exit;
    }

    $analysis = hira_ai_analyze($conn, $symptom, $key, $model);
    $analysis['ok'] = true;

    echo json_encode($analysis, JSON_UNESCAPED_UNICODE);
    exit;
}
```[cite: 16]

