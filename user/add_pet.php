<?php
session_start();
include 'header.php';
include '../config/dp.php';

if (!isset($_SESSION['user'])) {
    header("Location: ../auth/login.php");
    exit;
}

// Define options for pet type and breed
$petTypes = ['Dog', 'Cat', 'Rabbit', 'Bird', 'Other'];
$breeds = [
    'Dog' => ['Labrador', 'Pug', 'Beagle', 'Bulldog', 'Other'],
    'Cat' => ['Persian', 'Siamese', 'Maine Coon', 'Sphynx', 'Other'],
    'Rabbit' => ['Netherland Dwarf', 'Lionhead', 'Flemish Giant', 'Other'],
    'Bird' => ['Parakeet', 'Canary', 'Cockatiel', 'Other'],
    'Other' => ['Other']
];

if (isset($_POST['add_pet'])) {
    $user_id = $_SESSION['user']['id'];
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
        $image = 'default_pet.jpg';
    }

    $query = "INSERT INTO pets (user_id, name, type, breed, age, image) 
              VALUES ('$user_id','$name','$type','$breed','$age','$image')";
    mysqli_query($conn, $query);

    header("Location: pets.php");
    exit;
}
?>

<div class="feature-container" style="background:#fdf6e3; padding:30px; border-radius:10px; max-width:500px; margin:40px auto; box-shadow:0 2px 15px rgba(0,0,0,0.1);">
    <h2 class="feature-title" style="color:#2c3e50;">➕ Add New Pet</h2>
    <p class="feature-subtitle" style="color:#7f8c8d;">Fill in your pet's details below 🐾</p>

    <form method="POST" enctype="multipart/form-data" class="add-pet-form" style="display:flex; flex-direction:column; gap:15px; margin-top:20px;">
        <input type="text" name="name" placeholder="Pet Name" required style="padding:10px; border-radius:5px; border:1px solid #ccc;">

        <select name="type" id="type" required style="padding:10px; border-radius:5px; border:1px solid #ccc;">
            <option value="" disabled selected>Select Pet Type</option>
            <?php foreach ($petTypes as $type): ?>
                <option value="<?php echo $type; ?>"><?php echo $type; ?></option>
            <?php endforeach; ?>
        </select>

        <input type="text" name="breed" id="breed" list="breed-options" placeholder="Select or type breed" required style="padding:10px; border-radius:5px; border:1px solid #ccc;">
        <datalist id="breed-options"></datalist>

        <input type="number" name="age" placeholder="Age" min="0" style="padding:10px; border-radius:5px; border:1px solid #ccc;">

        <input type="file" name="image" required style="padding:10px; border-radius:5px; border:1px solid #ccc;">

        <button type="submit" name="add_pet" class="feature-btn" style="background:#3498db; color:white; padding:10px; border:none; border-radius:5px; cursor:pointer; font-size:16px;">Add Pet 🐶</button>
    </form>
</div>

<script>
// Update breed suggestions based on selected pet type while still allowing custom text.
const typeSelect = document.getElementById('type');
const breedInput = document.getElementById('breed');
const breedOptions = document.getElementById('breed-options');

const breeds = <?php echo json_encode($breeds); ?>;

typeSelect.addEventListener('change', function() {
    const selectedType = this.value;
    breedInput.value = '';
    breedOptions.innerHTML = '';
    if(breeds[selectedType]) {
        breeds[selectedType].forEach(function(b){
            const option = document.createElement('option');
            option.value = b;
            breedOptions.appendChild(option);
        });
    }
});
</script>

<?php include 'footer.php'; ?>
