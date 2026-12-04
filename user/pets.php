<?php
session_start();

/* Protect page */
if (!isset($_SESSION['user'])) {
    header("Location: ../auth/login.php");
    exit;
}

include 'header.php';
include '../config/dp.php';

$user_id = $_SESSION['user']['id'];

// Fetch pets for logged-in user
$query = "SELECT * FROM pets WHERE user_id = $user_id";
$result = mysqli_query($conn, $query);

// Define gradients for pet types
$typeColors = [
    'Dog' => 'linear-gradient(135deg, #f6d365, #fda085)',
    'Cat' => 'linear-gradient(135deg, #a1c4fd, #c2e9fb)',
    'Rabbit' => 'linear-gradient(135deg, #ffecd2, #fcb69f)',
    'Bird' => 'linear-gradient(135deg, #cfd9df, #e2ebf0)',
    'Other' => 'linear-gradient(135deg, #d4fc79, #96e6a1)'
];
?>

<div class="dashboard-container" style="background-color:#fdf6e3; min-height:80vh; padding:30px;">

    <div class="pets-header" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
        <h2 style="color:#2c3e50;">🐾 My Pets</h2>
        <a href="add_pet.php" class="add-pet-btn" style="background:linear-gradient(135deg, #ff8a00, #ff5f6d); color:white; padding:8px 15px; border-radius:5px; text-decoration:none;">➕ Add Pet</a>
    </div>

    <?php if (mysqli_num_rows($result) > 0): ?>
        <div class="pets-grid" style="display:flex; flex-wrap:wrap; gap:20px;">
            <?php while ($pet = mysqli_fetch_assoc($result)):
                $gradient = $typeColors[$pet['type']] ?? $typeColors['Other'];
            ?>
                <div class="pet-card" style="background:<?php echo $gradient; ?>; border-radius:10px; width:220px; overflow:hidden; color:#2c3e50; box-shadow:0 2px 10px rgba(0,0,0,0.1); transition: transform 0.2s;">
                    <img src="../assets/images/<?php echo $pet['image'] ?: 'default_pet.jpg'; ?>" alt="Pet Image" style="width:100%; height:150px; object-fit:cover;">
                    <div class="pet-info" style="padding:10px;">
                        <h3><?php echo htmlspecialchars($pet['name']); ?></h3>
                        <p>🐕 Type: <?php echo htmlspecialchars($pet['type']); ?></p>
                        <p>🧬 Breed: <?php echo htmlspecialchars($pet['breed']); ?></p>
                        <p>🎂 Age: <?php echo htmlspecialchars($pet['age']); ?></p>

                        <div class="pet-actions" style="margin-top:10px;">
                            <a href="edit_pet.php?id=<?php echo $pet['id']; ?>" style="margin-right:10px; color:#f39c12; text-decoration:none;">✏️ Edit</a>
                            <a href="delete_pet.php?id=<?php echo $pet['id']; ?>" class="danger"
                               onclick="return confirm('Delete this pet?');" style="color:#e74c3c; text-decoration:none;">🗑 Delete</a>
                        </div>
                    </div>
                </div>
            <?php endwhile; ?>
        </div>
    <?php else: ?>
        <p class="no-pets" style="text-align:center; margin-top:50px; font-size:18px; color:#7f8c8d;">No pets added yet 🐾</p>
    <?php endif; ?>

</div>

<?php include 'footer.php'; ?>