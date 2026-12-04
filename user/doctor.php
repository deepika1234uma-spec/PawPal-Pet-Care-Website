<?php
session_start();
if (!isset($_SESSION['user'])) {
    header('Location: ../index.php');
    exit;
}
include 'header.php';

$isEmergency = isset($_GET['emergency']) && $_GET['emergency'] == '1';
?>

<div class="doctor-wrap">
    <h2>Doctor Consultation</h2>

    <?php if ($isEmergency): ?>
        <div class="emergency-box">
            <h3>Emergency Mode</h3>
            <p>Use video call immediately for urgent pet help.</p>
        </div>
    <?php endif; ?>

    <div class="doctor-actions">
        <a href="tel:+919999999999" class="act-btn call-btn">Call Doctor</a>
        <a href="https://wa.me/919999999999" target="_blank" class="act-btn chat-btn">Chat on WhatsApp</a>
        <a href="https://meet.google.com" target="_blank" class="act-btn video-btn">Join Video Call</a>
    </div>

    <a href="appointment.php" class="back-link">Back to Appointments</a>
</div>

<style>
.doctor-wrap{padding:24px;background:#fff7ef;text-align:center}
.emergency-box{max-width:560px;margin:10px auto 16px;background:#fee2e2;color:#991b1b;padding:12px;border-radius:10px}
.doctor-actions{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin:12px 0}
.act-btn{text-decoration:none;color:#fff;padding:10px 14px;border-radius:8px;font-weight:700}
.call-btn{background:#0f766e}
.chat-btn{background:#2563eb}
.video-btn{background:#dc2626}
.back-link{text-decoration:none;color:#334155;font-weight:700}
</style>

<?php include 'footer.php'; ?>
