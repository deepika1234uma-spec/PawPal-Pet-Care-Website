<?php
session_start();
include 'header.php';
include '../config/dp.php';

if (!isset($_SESSION['user'])) {
    header("Location: ../auth/login.php");
    exit;
}

/* Check pet id */
if (!isset($_GET['id'])) {
    echo "<p style='padding:20px'>Pet not found ❌</p>";
    include 'footer.php';
    exit;
}

$pet_id = (int) $_GET['id'];
$user_id = $_SESSION['user']['id'];

/* Fetch pet */
$query = "SELECT * FROM pets WHERE id = $pet_id AND user_id = $user_id";
$result = mysqli_query($conn, $query);

if (mysqli_num_rows($result) == 0) {
    echo "<p style='padding:20px'>Pet not found ❌</p>";
    include 'footer.php';
    exit;
}

$pet = mysqli_fetch_assoc($result);

/* Handle form submission */
if (isset($_POST['update_pet'])) {
    $name = $_POST['name'];
    $type = $_POST['type'];
    $breed = $_POST['breed'];
    $age = $_POST['age'];

    // Handle image upload
    $image = $_FILES['image']['name'];
    if ($image) {
        $tmp_name = $_FILES['image']['tmp_name'];
        move_uploaded_file($tmp_name, "../assets/images/$image");
    } else {
        $image = $pet['image']; // keep old image if none uploaded
    }

    $update_query = "UPDATE pets 
                     SET name='$name', type='$type', breed='$breed', age='$age', image='$image' 
                     WHERE id=$pet_id AND user_id=$user_id";

    mysqli_query($conn, $update_query);

    header("Location: pets.php");
    exit;
}
?>

<div class="feature-container">
    <h2 class="feature-title">✏️ Edit Pet</h2>
    <p class="feature-subtitle">Update your pet's details 🐾</p>

    <form method="POST" enctype="multipart/form-data" class="add-pet-form">
        <input type="text" name="name" value="<?php echo htmlspecialchars($pet['name']); ?>" placeholder="Pet Name" required><br><br>
        <input type="text" name="type" value="<?php echo htmlspecialchars($pet['type']); ?>" placeholder="Pet Type (Dog, Cat)" required><br><br>
        <input type="text" name="breed" value="<?php echo htmlspecialchars($pet['breed']); ?>" placeholder="Breed"><br><br>
        <input type="number" name="age" value="<?php echo htmlspecialchars($pet['age']); ?>" placeholder="Age"><br><br>
        <p>Current Image:</p>
        <img src="../assets/images/<?php echo $pet['image'] ?: 'default_pet.jpg'; ?>" alt="Pet Image" style="width:150px; height:150px; border-radius:10px; object-fit:cover;"><br><br>
        <input type="file" name="image"><br><br>
        <button type="submit" name="update_pet" class="feature-btn">Update Pet ✅</button>
    </form>

    <br>
    <a href="pets.php" class="btn-landing">⬅ Back to My Pets</a>
</div>

<?php include 'footer.php'; ?>