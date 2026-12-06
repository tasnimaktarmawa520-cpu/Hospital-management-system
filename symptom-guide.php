<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Safely try connecting using existing db.php or fallback credentials
$conn = null;
if (file_exists(__DIR__ . '/db.php')) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @mysqli_connect("localhost", "root", "", "hira_db");
    // NOTE: InfinityFree-তে আপলোড করলে উপরের লাইনে আপনার Hosting MySQL Host, User, Pass, DB দিন
} else {
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @mysqli_connect("localhost", "root", "", "hira_db");
}

if ($conn) {
    mysqli_set_charset($conn, "utf8mb4");
}

function clean_text($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function match_keyword($text, $kw) {
    if (preg_match('/^[a-z0-9\s]+$/i', $kw)) {
        return preg_match('/\b' . preg_quote($kw, '/') . '\b/i', $text) === 1;
    }
    if (function_exists('mb_stripos')) {
        return mb_stripos($text, $kw, 0, 'UTF-8') !== false;
    }
    return stripos($text, $kw) !== false;
}

$symptomInput = trim($_POST['symptom'] ?? $_GET['symptom'] ?? '');
$matchedDepartment = '';
$aiReason = '';
$urgentAlert = false;
$suggestedDoctors = [];

if ($symptomInput !== '') {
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
            'reason' => 'Chest pain, palpitations, shortness of breath, or blood pressure issues require prompt consultation with a Cardiologist.'
        ],
        [
            'dept' => 'Neurology',
            'urgent' => false,
            'keywords' => [
                'headache', 'migraine', 'dizziness', 'seizure', 'numbness', 'paralysis',
                'stroke', 'nerve', 'matha batha', 'matha betha', 'matha ghora', 'matha ghura',
                'মাথা ব্যথা', 'মাথাব্যথা', 'মাথা ঘোরা', 'মাইগ্রেন', 'খিঁচুনি', 'স্ট্রোক'
            ],
            'reason' => 'Severe headaches, dizziness, numbness, or nerve-related symptoms should be evaluated by a Neurology specialist.'
        ],
        [
            'dept' => 'Orthopedics',
            'urgent' => false,
            'keywords' => [
                'bone', 'joint', 'back pain', 'knee', 'fracture', 'neck pain', 'shoulder',
                'muscle', 'komor batha', 'komor betha', 'hatu batha', 'hatu betha', 'har batha',
                'কোমর ব্যথা', 'হাঁটু ব্যথা', 'হাড় ব্যথা', 'জয়েন্ট ব্যথা', 'ঘাড় ব্যথা'
            ],
            'reason' => 'Bone, joint, back, neck, or knee pain is best treated by an Orthopedics specialist.'
        ],
        [
            'dept' => 'Gynecology',
            'urgent' => false,
            'keywords' => [
                'pregnancy', 'pregnant', 'period', 'menstrual', 'pcos', 'gyne', 'female',
                'masik', 'mashik', 'গর্ভাবস্থা', 'পিরিয়ড', 'মাসিক', 'গাইনি'
            ],
            'reason' => 'Pregnancy care or gynecological concerns require consultation with a Gynecology & Obstetrics specialist.'
        ],
        [
            'dept' => 'Pediatrics',
            'urgent' => false,
            'keywords' => [
                'child', 'baby', 'kid', 'infant', 'newborn', 'baccha', 'shishu',
                'বাচ্চা', 'শিশু', 'নবজাতক'
            ],
            'reason' => 'Health concerns in infants or children should be evaluated by a Pediatrician.'
        ],
        [
            'dept' => 'ENT',
            'urgent' => false,
            'keywords' => [
                'ear', 'nose', 'throat', 'tonsil', 'sinus', 'hearing', 'kan', 'nak',
                'gola batha', 'gola betha', 'গলা ব্যথা', 'টনসিল', 'কান', 'নাক', 'সাইনাস'
            ],
            'reason' => 'Ear, nose, throat, sinus, or tonsil issues should be checked by an ENT specialist.'
        ],
        [
            'dept' => 'Dermatology',
            'urgent' => false,
            'keywords' => [
                'skin', 'rash', 'allergy', 'itch', 'itching', 'acne', 'hair fall', 'fungal',
                'chulkani', 'elergy', 'চুলকানি', 'এলার্জি', 'অ্যালার্জি', 'ব্রণ', 'চুল পড়া', 'চর্ম'
            ],
            'reason' => 'Skin rashes, allergies, itching, acne, or hair fall require a Dermatologist.'
        ],
        [
            'dept' => 'Ophthalmology',
            'urgent' => false,
            'keywords' => [
                'eye', 'vision', 'blur', 'red eye', 'chokh', 'চোখ', 'চোখে', 'ঝাপসা'
            ],
            'reason' => 'Redness, eye pain, watering, or blurred vision should be examined by an Eye (Ophthalmology) specialist.'
        ],
        [
            'dept' => 'Dental',
            'urgent' => false,
            'keywords' => [
                'tooth', 'teeth', 'toothache', 'gum', 'dental', 'dat batha', 'dant batha',
                'dat betha', 'দাঁত ব্যথা', 'দাঁতে ব্যথা', 'মাড়ি'
            ],
            'reason' => 'Toothache or gum problems require treatment from a Dental specialist.'
        ],
        [
            'dept' => 'Medicine',
            'urgent' => false,
            'keywords' => [
                'fever', 'cold', 'cough', 'flu', 'weakness', 'gastric', 'acidity', 'stomach',
                'diarrhea', 'vomiting', 'diabetes', 'typhoid', 'dengue', 'jor', 'jwor',
                'kashi', 'sordi', 'pet batha', 'pet betha', 'bomi', 'durbol',
                'জ্বর', 'সর্দি', 'কাশি', 'দুর্বলতা', 'গ্যাস্ট্রিক', 'পেট ব্যথা', 'বমি', 'ডায়রিয়া'
            ],
            'reason' => 'Fever, cold, cough, gastric issues, or general weakness are best evaluated first by a Medicine specialist.'
        ]
    ];

    // Score each department to pick the best match
    $bestScore = 0;
    foreach ($rules as $rule) {
        $score = 0;
        foreach ($rule['keywords'] as $kw) {
            if (match_keyword($symptomInput, $kw)) {
                $score++;
            }
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $matchedDepartment = $rule['dept'];
            $aiReason = $rule['reason'];
            $urgentAlert = $rule['urgent'];
        }
    }

    if ($matchedDepartment === '') {
        $matchedDepartment = 'Medicine';
        $aiReason = 'Based on your symptoms, consulting a General Medicine specialist is the best first step for accurate diagnosis and treatment.';
    }

    if ($conn) {
        $likeDept = '%' . $matchedDepartment . '%';
        $stmt = @mysqli_prepare($conn, "SELECT * FROM doctors WHERE department LIKE ? LIMIT 6");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "s", $likeDept);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            if ($res) {
                while ($row = mysqli_fetch_assoc($res)) {
                    $suggestedDoctors[] = $row;
                }
            }
            mysqli_stmt_close($stmt);
        }

        if (empty($suggestedDoctors)) {
            $fallbackRes = @mysqli_query($conn, "SELECT * FROM doctors LIMIT 4");
            if ($fallbackRes) {
                while ($row = mysqli_fetch_assoc($fallbackRes)) {
                    $suggestedDoctors[] = $row;
                }
            }
        }
    }

    if (empty($suggestedDoctors)) {
        $suggestedDoctors = [
            [
                'id' => 1,
                'name' => 'Dr. Mahmudul Hasan',
                'department' => $matchedDepartment,
                'qualification' => 'MBBS, FCPS',
                'available_days' => 'Sat, Mon, Wed',
                'time_slots' => '10:00 AM - 04:00 PM',
                'consultation_fee' => '600'
            ],
            [
                'id' => 2,
                'name' => 'Dr. Nusrat Jahan',
                'department' => $matchedDepartment,
                'qualification' => 'MBBS, MD',
                'available_days' => 'Sun, Tue, Thu',
                'time_slots' => '04:00 PM - 08:00 PM',
                'consultation_fee' => '700'
            ]
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HIRA AI Symptom Checker - HIRA General Hospital</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f8fafc; color: #1e293b; line-height: 1.6; }
        .navbar {
            background: #ffffff; border-bottom: 1px solid #e2e8f0; padding: 12px 6%;
            display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;
        }
        .brand-box { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #0f172a; font-weight: 700; font-size: 20px; }
        .brand-icon {
            width: 34px; height: 34px; border-radius: 8px; background: #0d9488; color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 18px;
        }
        .nav-links { display: flex; align-items: center; gap: 20px; list-style: none; flex-wrap: wrap; }
        .nav-links a { text-decoration: none; color: #334155; font-weight: 500; font-size: 15px; }
        .nav-links a:hover, .nav-links a.active { color: #0d9488; font-weight: 600; }

        .dev-badge {
            display: inline-flex; align-items: center; gap: 8px;
            background: #ffffff; border: 1px solid #cbd5e1; border-radius: 10px;
            padding: 4px 12px; box-shadow: 0 3px 10px rgba(15, 23, 42, 0.08); line-height: 1.2;
        }
        .dev-badge-icon {
            width: 26px; height: 26px; border-radius: 50%; background: #be123c; color: #ffffff;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 13px; font-weight: 800; flex-shrink: 0;
        }
        .dev-badge-text { display: flex; flex-direction: column; }
        .dev-badge-text small { font-size: 10.5px; color: #64748b; font-weight: 500; }
        .dev-badge-text strong { font-size: 12.5px; color: #0f172a; font-weight: 700; }

        .container { max-width: 920px; margin: 36px auto; padding: 0 20px; }
        .ai-box {
            background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 28px;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.06);
        }
        .ai-header { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
        .ai-badge { background: #0d9488; color: #fff; font-weight: 700; padding: 4px 12px; border-radius: 999px; font-size: 12.5px; }
        .ai-box h1 { font-size: 26px; color: #0f172a; margin-bottom: 8px; }
        .ai-box p.sub { color: #64748b; font-size: 14.5px; margin-bottom: 18px; }

        textarea {
            width: 100%; min-height: 110px; padding: 14px; border: 1px solid #cbd5e1; border-radius: 10px;
            font-size: 15px; resize: vertical; outline: none; margin-bottom: 12px;
        }
        textarea:focus { border-color: #0d9488; box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.15); }

        .quick-label { font-size: 13px; color: #475569; font-weight: 600; margin-bottom: 8px; display: block; }
        .quick-tags { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; }
        .quick-tag {
            background: #f1f5f9; border: 1px solid #cbd5e1; color: #334155; padding: 6px 13px;
            border-radius: 999px; font-size: 13px; cursor: pointer;
        }
        .quick-tag:hover { background: #e2e8f0; }

        .btn-analyze {
            background: #0d9488; color: #ffffff; border: none; padding: 12px 24px;
            border-radius: 8px; font-size: 15.5px; font-weight: 600; cursor: pointer;
        }
        .btn-analyze:hover { background: #0f766e; }

        .result-card {
            margin-top: 26px; background: #f0fdfa; border: 1px solid #99f6e4; border-radius: 12px; padding: 20px;
        }
        .urgent-banner {
            background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c;
            padding: 10px 14px; border-radius: 8px; font-weight: 600; font-size: 14px; margin-bottom: 14px;
        }
        .dept-highlight {
            display: inline-block; background: #0f766e; color: #fff;
            padding: 4px 12px; border-radius: 6px; font-weight: 700; font-size: 15px; margin-left: 6px;
        }
        .doctor-grid {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; margin-top: 18px;
        }
        .doc-card {
            background: #ffffff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 16px;
            display: flex; flex-direction: column; justify-content: space-between; gap: 10px;
        }
        .doc-card h3 { font-size: 17px; color: #0f172a; }
        .doc-meta { font-size: 13.5px; color: #475569; }
        .btn-book {
            display: inline-block; text-align: center; background: #2563eb; color: #fff;
            text-decoration: none; padding: 8px 12px; border-radius: 7px; font-size: 14px; font-weight: 600;
        }
        .btn-book:hover { background: #1d4ed8; }
        .disclaimer { margin-top: 16px; font-size: 12.5px; color: #64748b; }

        footer {
            background: #0f172a; color: #cbd5e1; text-align: center; padding: 20px 6%;
            margin-top: 50px; font-size: 13.5px;
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="brand-box">
        <span class="brand-icon">+</span>
        <span>HIRA General Hospital</span>
    </a>
    <ul class="nav-links">
        <li><a href="index.php">Home</a></li>
        <li><a href="appointments.php">Appointments</a></li>
        <li><a href="symptom-guide.php" class="active">Symptom Guide (AI)</a></li>
        <li><a href="login.php">Login</a></li>
        <li>
            <div class="dev-badge">
                <span class="dev-badge-icon">T</span>
                <div class="dev-badge-text">
                    <small>Developed by</small>
                    <strong>Tasnim Akter Mawa</strong>
                </div>
            </div>
        </li>
    </ul>
</nav>

<div class="container">
    <div class="ai-box">
        <div class="ai-header">
            <span class="ai-badge">HIRA AI Symptom Checker</span>
        </div>
        <h1>Describe Your Symptoms</h1>
        <p class="sub">Enter your symptoms in English, Banglish, or বাংলা — HIRA AI will suggest the right department and doctors.</p>

        <form method="POST" action="">
            <textarea id="symptom" name="symptom" placeholder="e.g. Fever and body ache, জর ও কাশি, chest pain, headache, or skin rash..." required><?php echo clean_text($symptomInput); ?></textarea>

            <span class="quick-label">Quick Sample Symptoms:</span>
            <div class="quick-tags">
                <button type="button" class="quick-tag" onclick="setSymptom('Fever, cold, and weakness for 3 days')">Fever &amp; Weakness</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Mild chest pain and shortness of breath')">Chest Pain</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Severe headache and dizziness')">Headache &amp; Dizziness</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Lower back and knee joint pain')">Back &amp; Knee Pain</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Skin rash and severe itching')">Skin Allergy</button>
            </div>

            <button type="submit" class="btn-analyze">Find Suggested Doctors</button>
        </form>

        <?php if ($symptomInput !== ''): ?>
            <div class="result-card">
                <?php if ($urgentAlert): ?>
                    <div class="urgent-banner">Urgent Notice: Chest pain or breathing difficulty can be serious. Please seek immediate medical attention or visit the emergency unit.</div>
                <?php endif; ?>

                <div>
                    <strong>Recommended Department:</strong>
                    <span class="dept-highlight"><?php echo clean_text($matchedDepartment); ?></span>
                </div>
                <p style="margin-top: 10px; color: #1e293b; font-size: 14.5px;"><?php echo clean_text($aiReason); ?></p>

                <h2 style="font-size: 18px; margin-top: 20px; color: #0f172a;">HIRA General Hospital — Suggested Doctors</h2>
                <div class="doctor-grid">
                    <?php foreach ($suggestedDoctors as $doc): ?>
                        <?php
                            $docName = $doc['name'] ?? 'Doctor';
                            $docDept = $doc['department'] ?? ($doc['specialization'] ?? $matchedDepartment);
                            $docQual = $doc['qualification'] ?? 'MBBS, Specialist';
                            $docDays = $doc['available_days'] ?? 'Sat, Mon, Wed';
                            $docTime = $doc['time_slots'] ?? ($doc['available_time'] ?? '10:00 AM - 04:00 PM');
                            $docFee  = $doc['consultation_fee'] ?? '500';
                            $docId   = (int)($doc['id'] ?? 1);
                        ?>
                        <div class="doc-card">
                            <div>
                                <h3><?php echo clean_text($docName); ?></h3>
                                <div class="doc-meta"><strong>Department:</strong> <?php echo clean_text($docDept); ?></div>
                                <div class="doc-meta"><strong>Qualification:</strong> <?php echo clean_text($docQual); ?></div>
                                <div class="doc-meta"><strong>Schedule:</strong> <?php echo clean_text($docDays); ?> (<?php echo clean_text($docTime); ?>)</div>
                                <div class="doc-meta"><strong>Consultation Fee:</strong> BDT <?php echo clean_text($docFee); ?></div>
                            </div>
                            <a href="appointments.php?doctor_id=<?php echo $docId; ?>&department=<?php echo urlencode($docDept); ?>" class="btn-book">Book Appointment</a>
                        </div>
                    <?php endforeach; ?>
                </div>

                <p class="disclaimer">* This tool provides initial department guidance only. For emergencies, please contact the hospital emergency department directly.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<footer>
    &copy; <?php echo date('Y'); ?> HIRA General Hospital — All Rights Reserved | Developed by <strong style="color:#ffffff;">Tasnim Akter Mawa</strong>
</footer>

<script>
function setSymptom(text) {
    document.getElementById('symptom').value = text;
}
</script>

</body>
</html>