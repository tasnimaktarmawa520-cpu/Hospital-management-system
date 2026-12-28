<?php
// Forward old ai.php links to symptom-guide.php
$link = 'symptom-guide.php';
if (isset($_GET['symptom']) && trim((string) $_GET['symptom']) !== '') {
    $link .= '?symptom=' . urlencode(trim((string) $_GET['symptom']));
}
header('Location: ' . $link);
exit;