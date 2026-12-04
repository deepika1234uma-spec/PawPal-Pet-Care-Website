<?php
session_start();

/* Protect dashboard */
if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit;
}

$isAdmin = ((int)($_SESSION['user']['is_admin'] ?? 0) === 1) || (strtolower($_SESSION['user']['email'] ?? '') === 'admin@pawpal.com');
if ($isAdmin) {
    header("Location: ../admin/dashboard.php");
    exit;
}

$isProvider = ((int)($_SESSION['user']['is_provider'] ?? 0) === 1) || (strtolower($_SESSION['user']['email'] ?? '') === 'deepika567890email.com@gmail.com');
if ($isProvider) {
    header("Location: ../provider/dashboard.php");
    exit;
}

$displayName = trim((string)($_SESSION['user']['name'] ?? ''));
if ($displayName === '') {
    $email = (string)($_SESSION['user']['email'] ?? '');
    $displayName = $email !== '' ? explode('@', $email)[0] : 'User';
}
$userEmail = strtolower(trim((string)($_SESSION['user']['email'] ?? '')));
if ($userEmail === 'deepika1234email.com@gmail.com') {
    $displayName = 'Deepika';
}

$slideDirFs = __DIR__ . '/../assets/images/slides';
$slideDirWeb = '../assets/images/slides';

$defaultSlides = [
    ['title' => 'Dog Food 1', 'src' => '../assets/images/shop/dogff1.webp'],
    ['title' => 'Dog Food 2', 'src' => '../assets/images/shop/dogff2.webp'],
    ['title' => 'Dog Food 3', 'src' => '../assets/images/shop/dogff3.webp'],
    ['title' => 'Dog Food 4', 'src' => '../assets/images/shop/dogff4.webp'],
    ['title' => 'Dog Food 5', 'src' => '../assets/images/shop/dogff5.webp'],
    ['title' => 'Dog Food 6', 'src' => '../assets/images/shop/dogff6.webp']
];

$slides = [];
$uploadedFiles = [];
if (is_dir($slideDirFs)) {
    $entries = scandir($slideDirFs);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $slideDirFs . '/' . $entry;
            if (!is_file($full)) continue;
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $uploadedFiles[] = $full;
            }
        }
    }
}
if (count($uploadedFiles) > 0) {
    natsort($uploadedFiles);
    $idx = 1;
    foreach ($uploadedFiles as $file) {
        $slides[] = [
            'title' => 'Uploaded Slide ' . $idx,
            'src' => $slideDirWeb . '/' . basename($file)
        ];
        $idx++;
    }
}
if (count($slides) === 0) {
    $slides = $defaultSlides;
}

include 'header.php';
?>

<div class="dashboard-container dashboard-home">
    <h2>Welcome <?php echo htmlspecialchars($displayName); ?></h2>
    <p>Your pet care dashboard</p>

    <div class="dashboard-menu">
        <button onclick="location.href='pets.php'">My Pets</button>
        <button onclick="location.href='appointment.php'">Appointments</button>
        <button onclick="location.href='petcare_locations.php'">Nearby Pet Care</button>
        <button onclick="location.href='grooming.php'">Grooming Shops</button>
        <button onclick="location.href='pet_sitters.php'">Pet Care When Away</button>
        <button onclick="location.href='shop.php'">Shop</button>
        <button onclick="location.href='wishlist.php'">Wishlist</button>
        <button onclick="location.href='orders.php'">Track Orders</button>
        <button onclick="location.href='user_profile.php'">My Profile</button>
        <button onclick="location.href='../auth/logout.php'">Logout</button>
    </div>

    <div class="dog-slider-wrap">
        <div class="dog-slider">
            <div class="dog-track">
                <?php foreach ($slides as $s): ?>
                <div class="dog-card"><img src="<?php echo htmlspecialchars($s['src']); ?>" alt="<?php echo htmlspecialchars($s['title']); ?>"><p><?php echo htmlspecialchars($s['title']); ?></p></div>
                <?php endforeach; ?>
                <?php foreach ($slides as $s): ?>
                <div class="dog-card"><img src="<?php echo htmlspecialchars($s['src']); ?>" alt="<?php echo htmlspecialchars($s['title']); ?>"><p><?php echo htmlspecialchars($s['title']); ?></p></div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <p class="dashboard-contact">Need help? Contact us at <a href="mailto:deepika1234uma@gmail.com">deepika1234uma@gmail.com</a></p>
</div>

<?php include 'footer.php'; ?>
