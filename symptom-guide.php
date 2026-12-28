<?php
require_once 'ai_api.php';

$isLoggedIn = is_logged_in();
$loggedUserName = $_SESSION['full_name'] ?? ($_SESSION['user_name'] ?? 'User');

$symptomInput = trim($_POST['symptom'] ?? $_GET['symptom'] ?? '');
$analysis = null;

if ($symptomInput !== '') {
    $analysis = hira_ai_analyze($conn, $symptomInput, $GEMINI_API_KEY ?? '');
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
        .ai-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 10px; }
        .ai-badge { background: #0d9488; color: #fff; font-weight: 700; padding: 4px 12px; border-radius: 999px; font-size: 12.5px; }
        .api-pill { background: #e0f2fe; color: #0369a1; font-weight: 600; padding: 4px 10px; border-radius: 999px; font-size: 12px; }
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
        .advice-box {
            margin-top: 10px; background: #ffffff; border-left: 4px solid #0284c7;
            padding: 10px 14px; border-radius: 6px; font-size: 14px; color: #334155;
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
        <li><a href="doctors.php">Doctors</a></li>
        <li><a href="appointments.php">Appointments</a></li>
        <li><a href="symptom-guide.php" class="active">Symptom Guide (AI)</a></li>
        <?php if ($isLoggedIn): ?>
            <li><a href="dashboard.php">Dashboard (<?php echo h($loggedUserName); ?>)</a></li>
            <li><a href="logout.php">Logout</a></li>
        <?php else: ?>
            <li><a href="login.php">Login</a></li>
        <?php endif; ?>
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
            <span class="api-pill"><?php echo !empty($GEMINI_API_KEY) ? 'AI API Connected (Gemini)' : 'Smart Triage Engine Active'; ?></span>
        </div>
        <h1>Describe Your Symptoms</h1>
        <p class="sub">Enter your symptoms in English, Banglish, or বাংলা — HIRA AI will recommend the right department, self-care tip, and available doctors.</p>

        <form method="POST" action="symptom-guide.php" id="aiForm">
            <textarea id="symptom" name="symptom" placeholder="e.g. Fever and body ache, জ্বর ও কাশি, chest pain, headache, or skin rash..." required><?php echo h($symptomInput); ?></textarea>

            <span class="quick-label">Quick Sample Symptoms:</span>
            <div class="quick-tags">
                <button type="button" class="quick-tag" onclick="setSymptom('Fever, cold, and weakness for 3 days')">Fever &amp; Weakness</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Mild chest pain and shortness of breath')">Chest Pain</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Severe headache and dizziness')">Headache &amp; Dizziness</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Lower back and knee joint pain')">Back &amp; Knee Pain</button>
                <button type="button" class="quick-tag" onclick="setSymptom('Skin rash and severe itching')">Skin Allergy</button>
            </div>

            <button type="submit" class="btn-analyze" id="analyzeBtn">Find Suggested Doctors</button>
        </form>

        <div id="aiResultContainer">
            <?php if ($analysis): ?>
                <div class="result-card">
                    <?php if (!empty($analysis['urgent'])): ?>
                        <div class="urgent-banner">Urgent Notice: Chest pain or breathing difficulty can be serious. Please seek immediate medical attention or visit the emergency unit.</div>
                    <?php endif; ?>

                    <div>
                        <strong>Recommended Department:</strong>
                        <span class="dept-highlight"><?php echo h($analysis['department']); ?></span>
                    </div>
                    <p style="margin-top: 10px; color: #1e293b; font-size: 14.5px;"><?php echo h($analysis['reason']); ?></p>

                    <?php if (!empty($analysis['advice'])): ?>
                        <div class="advice-box">
                            <strong>HIRA AI Tip:</strong> <?php echo h($analysis['advice']); ?>
                        </div>
                    <?php endif; ?>

                    <h2 style="font-size: 18px; margin-top: 20px; color: #0f172a;">HIRA General Hospital — Suggested Doctors</h2>
                    <div class="doctor-grid">
                        <?php foreach ($analysis['doctors'] as $doc): ?>
                            <?php
                                $docName = $doc['name'] ?? 'Doctor';
                                $docDept = $doc['department'] ?? ($doc['specialization'] ?? $analysis['department']);
                                $docQual = $doc['qualification'] ?? 'MBBS, Specialist';
                                $docDays = $doc['available_days'] ?? 'Sat, Mon, Wed';
                                $docTime = $doc['time_slots'] ?? ($doc['available_time'] ?? '10:00 AM - 04:00 PM');
                                $docFee  = $doc['consultation_fee'] ?? '500';
                                $docId   = (int) ($doc['id'] ?? 1);
                            ?>
                            <div class="doc-card">
                                <div>
                                    <h3><?php echo h($docName); ?></h3>
                                    <div class="doc-meta"><strong>Department:</strong> <?php echo h($docDept); ?></div>
                                    <div class="doc-meta"><strong>Qualification:</strong> <?php echo h($docQual); ?></div>
                                    <div class="doc-meta"><strong>Schedule:</strong> <?php echo h($docDays); ?> (<?php echo h($docTime); ?>)</div>
                                    <div class="doc-meta"><strong>Consultation Fee:</strong> BDT <?php echo h($docFee); ?></div>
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
</div>

<footer>
    &copy; <?php echo date('Y'); ?> HIRA General Hospital — All Rights Reserved | Developed by <strong style="color:#ffffff;">Tasnim Akter Mawa</strong>
</footer>

<script>
function setSymptom(text) {
    document.getElementById('symptom').value = text;
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str ?? '';
    return div.innerHTML;
}

document.getElementById('aiForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const symptom = document.getElementById('symptom').value.trim();
    if (!symptom) return;

    const btn = document.getElementById('analyzeBtn');
    const out = document.getElementById('aiResultContainer');
    btn.disabled = true;
    btn.textContent = 'Analyzing with HIRA AI...';

    try {
        const res = await fetch('ai_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ symptom })
        });
        const data = await res.json();

        if (!data.ok) {
            this.submit();
            return;
        }

        let html = '<div class="result-card">';
        if (data.urgent) {
            html += '<div class="urgent-banner">Urgent Notice: Chest pain or breathing difficulty can be serious. Please seek immediate medical attention or visit the emergency unit.</div>';
        }
        html += '<div><strong>Recommended Department:</strong> <span class="dept-highlight">' + escapeHtml(data.department) + '</span></div>';
        html += '<p style="margin-top:10px; color:#1e293b; font-size:14.5px;">' + escapeHtml(data.reason) + '</p>';
        if (data.advice) {
            html += '<div class="advice-box"><strong>HIRA AI Tip:</strong> ' + escapeHtml(data.advice) + '</div>';
        }
        html += '<h2 style="font-size:18px; margin-top:20px; color:#0f172a;">HIRA General Hospital — Suggested Doctors</h2>';
        html += '<div class="doctor-grid">';

        (data.doctors || []).forEach(doc => {
            const dept = doc.department || doc.specialization || data.department;
            const time = doc.time_slots || doc.available_time || '10:00 AM - 04:00 PM';
            const id = parseInt(doc.id || 1, 10);
            html += '<div class="doc-card"><div>';
            html += '<h3>' + escapeHtml(doc.name || 'Doctor') + '</h3>';
            html += '<div class="doc-meta"><strong>Department:</strong> ' + escapeHtml(dept) + '</div>';
            html += '<div class="doc-meta"><strong>Qualification:</strong> ' + escapeHtml(doc.qualification || 'MBBS') + '</div>';
            html += '<div class="doc-meta"><strong>Schedule:</strong> ' + escapeHtml(doc.available_days || '') + ' (' + escapeHtml(time) + ')</div>';
            html += '<div class="doc-meta"><strong>Consultation Fee:</strong> BDT ' + escapeHtml(doc.consultation_fee || '500') + '</div>';
            html += '</div><a href="appointments.php?doctor_id=' + id + '&department=' + encodeURIComponent(dept) + '" class="btn-book">Book Appointment</a></div>';
        });

        html += '</div><p class="disclaimer">* This tool provides initial department guidance only. For emergencies, please contact the hospital emergency department directly.</p></div>';
        out.innerHTML = html;
    } catch (err) {
        this.submit();
    } finally {
        btn.disabled = false;
        btn.textContent = 'Find Suggested Doctors';
    }
});
</script>

</body>
</html>