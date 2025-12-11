<?php
session_start();

// --- 1. CONFIGURATION & DATABASE CONNECTION ---
$host = "sql100.byethost12.com"; 
$user = "b12_40649121";
$pass = "dompet123456"; 
$db   = "b12_40649121_dompet_db";

$conn = new mysqli($host, $user, $pass, $db);

if ($conn->connect_error) {
    die("Koneksi ke database gagal: " . $conn->connect_error);
}

// Helper: Format Rupiah
function formatRupiah($angka){
    return "Rp " . number_format($angka,0,',','.');
}

// --- 2. API ENDPOINT (AJAX HANDLER) ---
if (isset($_GET['action']) && $_GET['action'] == 'get_live_data') {
    header('Content-Type: application/json');
    
    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['status' => 'error', 'message' => 'Not logged in']);
        exit;
    }

    $uid = $_SESSION['user_id'];
    $q = $conn->query("SELECT balance, hide_balance, last_notification FROM users WHERE id = $uid");
    $data = $q->fetch_assoc();
    
    $notification = null;
    $last_notif_time = $data['last_notification'] ?? '2000-01-01 00:00:00';
    
    $notifQ = $conn->query("SELECT * FROM transactions WHERE recipient_id = $uid AND created_at > '$last_notif_time' ORDER BY created_at DESC LIMIT 1");
    
    if ($notifQ && $notifQ->num_rows > 0) {
        $notifRow = $notifQ->fetch_assoc();
        if ($notifRow['user_id'] != $uid) { 
             $notification = [
                'type' => 'transfer_in',
                'amount' => formatRupiah($notifRow['amount']),
                'description' => "Transfer Masuk! Cek Riwayat." 
            ];
            $conn->query("UPDATE users SET last_notification = NOW() WHERE id = $uid");
        }
    }

    echo json_encode([
        'status' => 'success',
        'raw_balance' => (float)$data['balance'],
        'formatted_balance' => $data['hide_balance'] ? '******' : formatRupiah($data['balance']), 
        'is_hidden' => (bool)$data['hide_balance'],
        'notification' => $notification
    ]);
    exit; 
}

// --- 3. BACKEND LOGIC ---
$page = $_GET['page'] ?? 'login';
$message = '';
$success_message = '';

// --- Logic: Register
if (isset($_POST['register'])) {
    $username = $_POST['username'];
    $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
    $fullname = $_POST['fullname'];
    $tanggal_lahir = $_POST['tanggal_lahir'] ?? null;
    $jenis_kelamin = $_POST['jenis_kelamin'] ?? null;
    $alamat_lengkap = $_POST['alamat_lengkap'] ?? null;
    $nomor_telepon = $_POST['nomor_telepon'] ?? null;
    $email = $_POST['email'] ?? $username . "@example.com"; 
    
    $stmt = $conn->prepare("INSERT INTO users (username, password, full_name, email, tanggal_lahir, jenis_kelamin, alamat_lengkap, nomor_telepon, balance, hide_balance) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0)");
    
    if ($stmt) {
        $stmt->bind_param("ssssssss", $username, $password, $fullname, $email, $tanggal_lahir, $jenis_kelamin, $alamat_lengkap, $nomor_telepon);
        if ($stmt->execute()) {
            $success_message = "Registrasi berhasil! Silakan login.";
            $page = 'login';
        } else {
            $message = "Gagal Daftar: Username/Email mungkin sudah dipakai.";
        }
    } else {
        $message = "Database Error.";
    }
}

// --- Logic: Login
if (isset($_POST['login'])) {
    $username = $_POST['username'];
    $password = $_POST['password'];
    
    $stmt = $conn->prepare("SELECT id, password, full_name, balance FROM users WHERE username = ?");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($row = $result->fetch_assoc()) {
        if (password_verify($password, $row['password'])) {
            $_SESSION['user_id'] = $row['id'];
            $_SESSION['name'] = $row['full_name'];
            $conn->query("UPDATE users SET last_login_at = NOW() WHERE id = " . $row['id']);
            header("Location: ?page=dashboard&login_msg=success"); 
            exit;
        }
    }
    $message = "Username atau password salah.";
}

// --- Logic: Logout
if ($page == 'logout') {
    session_destroy();
    header("Location: ?page=login");
    exit;
}

// Security Check
if (!isset($_SESSION['user_id']) && $page != 'login' && $page != 'register') {
    header("Location: ?page=login");
    exit;
}

// Ambil Data User
$userData = [];
if (isset($_SESSION['user_id'])) {
    $uid = $_SESSION['user_id'];
    $q = $conn->query("SELECT * FROM users WHERE id = $uid");
    $userData = $q->fetch_assoc();
}

// --- Logic: Toggle Hide Balance
if (isset($_GET['toggle_balance']) && $page == 'dashboard') {
    $uid = $_SESSION['user_id'];
    $current_state = $userData['hide_balance'] ? 0 : 1;
    $conn->query("UPDATE users SET hide_balance = $current_state WHERE id = $uid");
    header("Location: ?page=dashboard"); 
    exit;
}

// --- Logic: Transaksi
if (isset($_POST['transaksi'])) {
    $type = $_POST['type'];
    $amount = (float)$_POST['amount'];
    $desc = $_POST['description'];
    $uid = $_SESSION['user_id'];
    $recipient_id = 0; 
    $desc_for_sender = $desc;

    $check = $conn->query("SELECT balance FROM users WHERE id = $uid")->fetch_assoc();
    $currentBal = (float)$check['balance'];

    if ($amount <= 0) {
        $message = "Nominal harus lebih dari nol!";
    } elseif (($type == 'transfer' || $type == 'payment_qris')) {

        if ($type == 'transfer') {
            $stmt_rec = $conn->prepare("SELECT id, full_name, username FROM users WHERE username = ? AND id != ?");
            $stmt_rec->bind_param("si", $desc, $uid); 
            $stmt_rec->execute();
            $result_rec = $stmt_rec->get_result();
            
            if ($row_rec = $result_rec->fetch_assoc()) {
                $recipient_id = $row_rec['id'];
                $desc_for_sender = "Transfer ke " . $row_rec['full_name'];
                $desc_for_recipient = "Transfer dari " . $userData['full_name'];
            } else {
                $message = "Username penerima tidak ditemukan!";
                goto end_trx;
            }
        } 
        
        if ($currentBal < $amount) {
            $message = "Saldo tidak cukup!";
            goto end_trx;
        }

        $conn->begin_transaction();
        try {
            $stmt_out = $conn->prepare("INSERT INTO transactions (user_id, recipient_id, type, amount, description, status) VALUES (?, ?, ?, ?, ?, 'success')");
            $stmt_out->bind_param("iisds", $uid, $recipient_id, $type, $amount, $desc_for_sender);
            $stmt_out->execute();
            
            $conn->query("UPDATE users SET balance = balance - $amount WHERE id = $uid");

            if ($type == 'transfer' && $recipient_id > 0) { 
                $stmt_in = $conn->prepare("INSERT INTO transactions (user_id, recipient_id, type, amount, description, status) VALUES (?, ?, ?, ?, ?, 'success')");
                $stmt_in->bind_param("iisds", $recipient_id, $uid, $type, $amount, $desc_for_recipient); 
                $stmt_in->execute();
                $conn->query("UPDATE users SET balance = balance + $amount WHERE id = $recipient_id");
            }
            
            $conn->commit();
            header("Location: ?page=dashboard&msg=success"); 
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            $message = "Error Sistem: " . $e->getMessage();
        }

    } else { 
        $newBal = $currentBal + $amount;
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("INSERT INTO transactions (user_id, recipient_id, type, amount, description, status) VALUES (?, 0, ?, ?, ?, 'success')");
            $stmt->bind_param("isds", $uid, $type, $amount, $desc);
            $stmt->execute();
            
            $stmt2 = $conn->prepare("UPDATE users SET balance = ? WHERE id = ?");
            $stmt2->bind_param("di", $newBal, $uid);
            $stmt2->execute();
            
            $conn->commit();
            header("Location: ?page=dashboard&msg=success"); 
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            $message = "Top Up Gagal.";
        }
    }
    end_trx: 
}

// --- Logic: HAPUS Foto Profil ---
if (isset($_POST['delete_photo'])) {
    $uid = $_SESSION['user_id'];
    $q = $conn->query("SELECT profile_pic FROM users WHERE id = $uid");
    $d = $q->fetch_assoc();
    if ($d['profile_pic'] && file_exists("uploads/" . $d['profile_pic'])) {
        unlink("uploads/" . $d['profile_pic']); 
    }
    $conn->query("UPDATE users SET profile_pic = NULL WHERE id = $uid");
    header("Location: ?page=profile&msg=photo_deleted");
    exit;
}

// --- Logic: Update Profil & UPLOAD FOTO ---
if(isset($_POST['update_profile'])) {
    $uid = $_SESSION['user_id'];
    $fullname = $_POST['full_name'];
    $dob = $_POST['tanggal_lahir'];
    $gender = $_POST['jenis_kelamin'];
    $address = $_POST['alamat_lengkap'];
    $phone = $_POST['nomor_telepon'];

    // LOGIC UPLOAD FOTO
    if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png', 'gif'];
        $filename = $_FILES['profile_pic']['name'];
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        
        if (in_array($ext, $allowed)) {
            if ($userData['profile_pic'] && file_exists("uploads/" . $userData['profile_pic'])) {
                unlink("uploads/" . $userData['profile_pic']);
            }
            $newFilename = $uid . "_" . time() . "." . $ext;
            if (move_uploaded_file($_FILES['profile_pic']['tmp_name'], "uploads/" . $newFilename)) {
                $stmt = $conn->prepare("UPDATE users SET profile_pic = ? WHERE id = ?");
                $stmt->bind_param("si", $newFilename, $uid);
                $stmt->execute();
            } else {
                $message = "Gagal upload. Pastikan folder 'uploads' ada dan permission 777.";
            }
        }
    }

    $stmt = $conn->prepare("UPDATE users SET full_name = ?, tanggal_lahir = ?, jenis_kelamin = ?, alamat_lengkap = ?, nomor_telepon = ? WHERE id = ?");
    $stmt->bind_param("sssssi", $fullname, $dob, $gender, $address, $phone, $uid);
    $stmt->execute();
    
    if(!$message) {
        header("Location: ?page=profile&msg=updated");
        exit;
    }
}

// --- Logic: Ganti Email & Password
if (isset($_POST['change_email'])) {
    $new = $_POST['new_email']; $pass = $_POST['password_verif']; $uid = $_SESSION['user_id'];
    $q = $conn->query("SELECT password FROM users WHERE id = $uid")->fetch_assoc();
    if (password_verify($pass, $q['password'])) {
        $conn->query("UPDATE users SET email = '$new' WHERE id = $uid");
        header("Location: ?page=profile&msg=email_updated"); exit;
    } else { $message = "Password salah."; }
}
if (isset($_POST['change_password'])) {
    $old = $_POST['old_password']; $new = $_POST['new_password']; $uid = $_SESSION['user_id'];
    $q = $conn->query("SELECT password FROM users WHERE id = $uid")->fetch_assoc();
    if (password_verify($old, $q['password'])) {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $conn->query("UPDATE users SET password = '$hash' WHERE id = $uid");
        header("Location: ?page=profile&msg=password_updated"); exit;
    } else { $message = "Password lama salah."; }
}
?>

<!DOCTYPE html>
<html lang="id" class="">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DompetKu</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script> tailwind.config = { darkMode: 'class' } </script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .mobile-container { max-width: 480px; margin: 0 auto; min-height: 100vh; position: relative; box-shadow: 0 0 20px rgba(0,0,0,0.1); }
        .glass-card { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border-radius: 20px; transition: all 0.3s ease; }
        .pulse-update { animation: pulse-green 1s; }
        @keyframes pulse-green { 0% { transform: scale(1); } 50% { transform: scale(1.05); filter: brightness(1.2); } 100% { transform: scale(1); } }
        .bottom-nav { position: fixed; bottom: 0; width: 100%; max-width: 480px; border-top: 1px solid #eee; display: flex; justify-content: space-around; padding: 15px 0; z-index: 50; }
        .nav-item { text-align: center; font-size: 0.8rem; cursor: pointer; }
        .qr-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 100; display: none; align-items: center; justify-content: center; flex-direction: column; }
        .scan-line { width: 100%; height: 2px; background: #00ff00; position: absolute; animation: scan 2s infinite; }
        @keyframes scan { 0% {top: 0} 50% {top: 100%} 100% {top: 0} }
        #live-toast { position: fixed; top: 20px; left: 50%; transform: translateX(-50%); background: #333; color: white; padding: 10px 20px; border-radius: 50px; font-size: 0.8rem; opacity: 0; transition: opacity 0.5s; pointer-events: none; z-index: 200; }
        #login-toast { position: fixed; top: 20px; left: 50%; transform: translateX(-50%); background: #10B981; color: white; padding: 10px 20px; border-radius: 8px; font-size: 0.9rem; opacity: 0; transition: opacity 0.5s; pointer-events: none; z-index: 200; }
        /* Dropdown Menu Style */
        .photo-menu { display: none; position: absolute; top: 40px; right: 0; background: white; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15); z-index: 50; width: 120px; overflow: hidden; }
        .photo-menu button { display: block; width: 100%; text-align: left; padding: 10px 15px; font-size: 12px; color: #333; transition: background 0.2s; }
        .photo-menu button:hover { background: #f3f4f6; }
        .dark .photo-menu { background: #374151; }
        .dark .photo-menu button { color: #fff; }
        .dark .photo-menu button:hover { background: #4b5563; }
    </style>
</head>
<body class="bg-gray-100 dark:bg-gray-900 transition-colors duration-300">

<div class="mobile-container bg-white dark:bg-gray-800 pb-20 transition-colors duration-300">
    
    <div id="live-toast">Saldo diperbarui!</div>
    <div id="login-toast" class="flex items-center"><i class="fas fa-check-circle mr-2"></i>Login berhasil!</div>

    <?php if($message): ?>
        <div class="bg-red-100 dark:bg-red-900 border border-red-400 text-red-700 dark:text-red-200 px-4 py-3 rounded relative mx-4 mt-4 text-sm"><i class="fas fa-times-circle mr-2"></i><?= $message ?></div>
    <?php endif; ?>
    <?php if(isset($_GET['login_msg'])): ?>
        <script> document.addEventListener('DOMContentLoaded', () => { const t = document.getElementById('login-toast'); t.style.opacity = '1'; setTimeout(() => t.style.opacity = '0', 3000); }); </script>
    <?php endif; ?>
    <?php if(isset($_GET['msg']) && $_GET['msg']=='photo_deleted'): ?>
        <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mx-4 mt-4 text-sm">Foto profil dihapus.</div>
    <?php endif; ?>

    <?php if ($page == 'login'): ?>
    <div class="flex flex-col justify-center h-screen px-8 bg-white dark:bg-gray-800">
        <div class="text-center mb-8">
            <i class="fas fa-wallet text-6xl text-purple-600 mb-4"></i>
            <h1 class="text-3xl font-bold text-gray-800 dark:text-white">DompetKu</h1>
            <p class="text-gray-500 dark:text-gray-400">Dompet Digital Profesional</p>
        </div>
        <form method="POST">
            <div class="mb-4"><input type="text" name="username" placeholder="Username" class="w-full px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white border-none outline-none" required></div>
            <div class="mb-6"><input type="password" name="password" placeholder="Password" class="w-full px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white border-none outline-none" required></div>
            <button type="submit" name="login" class="w-full bg-purple-600 text-white py-3 rounded-lg font-bold hover:bg-purple-700">Masuk</button>
        </form>
        <div class="mt-6 text-center"><p class="text-gray-600 dark:text-gray-400">Belum punya akun? <a href="?page=register" class="text-purple-600 font-bold">Daftar Sekarang</a></p></div>
    </div>

    <?php elseif ($page == 'register'): ?>
    <div class="p-6 pt-10 bg-white dark:bg-gray-800 min-h-screen">
        <h2 class="text-2xl font-bold mb-6 text-gray-800 dark:text-white">Buat Akun Baru</h2>
        <form method="POST">
            <input type="text" name="fullname" placeholder="Nama Lengkap" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" required>
            <input type="text" name="username" placeholder="Username" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" required>
            <input type="email" name="email" placeholder="Email" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white">
            <label class="text-xs text-gray-500 block mb-1">Tanggal Lahir</label>
            <input type="date" name="tanggal_lahir" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" required>
            <select name="jenis_kelamin" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" required>
                <option value="" disabled selected>Pilih Jenis Kelamin</option>
                <option value="Pria">Pria</option>
                <option value="Wanita">Wanita</option>
            </select>
            <input type="text" name="nomor_telepon" placeholder="No Telepon" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" required>
            <textarea name="alamat_lengkap" placeholder="Alamat Lengkap" class="w-full mb-3 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" rows="2" required></textarea>
            <input type="password" name="password" placeholder="Password" class="w-full mb-6 px-4 py-3 rounded-lg bg-gray-100 dark:bg-gray-700 dark:text-white" required>
            <button type="submit" name="register" class="w-full bg-gray-800 dark:bg-gray-600 text-white py-3 rounded-lg font-bold">Daftar</button>
        </form>
        <div class="mt-4 text-center pb-10"><a href="?page=login" class="text-gray-500 dark:text-gray-400">Kembali ke Login</a></div>
    </div>

    <?php elseif ($page == 'dashboard'): ?>
    <div class="p-6">
        <div class="flex justify-between items-center mb-6">
            <div class="flex items-center gap-3">
                <?php if (!empty($userData['profile_pic']) && file_exists("uploads/" . $userData['profile_pic'])): ?>
                    <img src="uploads/<?= htmlspecialchars($userData['profile_pic']) ?>" class="w-10 h-10 rounded-full object-cover border border-gray-200">
                <?php else: ?>
                    <img src="https://ui-avatars.com/api/?name=<?= urlencode($userData['full_name']) ?>&background=random" class="w-10 h-10 rounded-full">
                <?php endif; ?>
                <div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Halo,</p>
                    <h3 class="font-bold text-gray-800 dark:text-white text-sm"><?= htmlspecialchars($userData['full_name']) ?></h3>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <button onclick="toggleDarkMode()" class="text-gray-400 hover:text-yellow-500 transition"><i class="fas fa-moon dark:hidden"></i><i class="fas fa-sun hidden dark:inline"></i></button>
                <a href="?page=profile" class="text-gray-400 hover:text-purple-600"><i class="fas fa-cog text-xl"></i></a>
            </div>
        </div>

        <div class="glass-card p-6 shadow-xl mb-8 relative overflow-hidden" id="balanceCard">
            <div class="absolute top-0 right-0 -mt-4 -mr-4 w-24 h-24 bg-white opacity-10 rounded-full"></div>
            <p class="text-sm opacity-80 mb-1">Total Saldo</p>
            <div class="flex justify-between items-center">
                <h2 id="liveBalance" class="text-3xl font-bold"><?= $userData['hide_balance'] ? '******' : formatRupiah($userData['balance']) ?></h2>
                <a href="?page=dashboard&toggle_balance=1" class="text-white text-xl p-2 rounded-full hover:bg-white hover:bg-opacity-20 transition"><i class="fas <?= $userData['hide_balance'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i></a>
            </div>
            <div class="mt-6 flex justify-between items-end"><p class="text-xs tracking-widest"><?= htmlspecialchars($userData['username']) ?></p><i class="fab fa-cc-visa text-3xl opacity-80"></i></div>
        </div>

        <div class="grid grid-cols-4 gap-4 mb-8">
            <a href="?page=topup" class="flex flex-col items-center gap-2"><div class="w-12 h-12 bg-green-100 dark:bg-green-900 text-green-600 dark:text-green-300 rounded-xl flex items-center justify-center text-xl hover:scale-110 transition"><i class="fas fa-plus"></i></div><span class="text-xs font-medium text-gray-600 dark:text-gray-400">Top Up</span></a>
            <a href="?page=transfer" class="flex flex-col items-center gap-2"><div class="w-12 h-12 bg-blue-100 dark:bg-blue-900 text-blue-600 dark:text-blue-300 rounded-xl flex items-center justify-center text-xl hover:scale-110 transition"><i class="fas fa-paper-plane"></i></div><span class="text-xs font-medium text-gray-600 dark:text-gray-400">Kirim</span></a>
            <button onclick="openQR()" class="flex flex-col items-center gap-2"><div class="w-12 h-12 bg-purple-100 dark:bg-purple-900 text-purple-600 dark:text-purple-300 rounded-xl flex items-center justify-center text-xl hover:scale-110 transition"><i class="fas fa-qrcode"></i></div><span class="text-xs font-medium text-gray-600 dark:text-gray-400">QRIS</span></button>
            <a href="?page=history" class="flex flex-col items-center gap-2"><div class="w-12 h-12 bg-orange-100 dark:bg-orange-900 text-orange-600 dark:text-orange-300 rounded-xl flex items-center justify-center text-xl hover:scale-110 transition"><i class="fas fa-history"></i></div><span class="text-xs font-medium text-gray-600 dark:text-gray-400">Riwayat</span></a>
        </div>

        <h3 class="font-bold text-gray-800 dark:text-white mb-4">Transaksi Terakhir</h3>
        <div class="space-y-4" id="transactionList">
            <?php
            $uid = $_SESSION['user_id'];
            $trx = $conn->query("SELECT * FROM transactions WHERE user_id = $uid OR recipient_id = $uid ORDER BY created_at DESC LIMIT 5");
            if ($trx->num_rows > 0):
                while($row = $trx->fetch_assoc()):
                    $isSender = $row['user_id'] == $uid;
                    $isPlus = ($row['type'] == 'topup') || (!$isSender && $row['recipient_id'] == $uid); 
                    $color = $isPlus ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400';
                    $icon = $isPlus ? 'fa-arrow-down' : 'fa-arrow-up';
                    if ($row['type'] == 'topup') $typeText = 'Top Up';
                    elseif ($isSender && $row['type'] == 'transfer') $typeText = 'Kirim Saldo';
                    elseif (!$isSender && $row['recipient_id'] == $uid) { $typeText = 'Transfer Masuk'; $icon = 'fa-arrow-down'; }
                    else $typeText = 'Pembayaran';
            ?>
            <div class="flex justify-between items-center bg-white dark:bg-gray-700 p-3 rounded-xl shadow-sm">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-gray-50 dark:bg-gray-600 rounded-full flex items-center justify-center text-gray-400"><i class="fas <?= $icon ?>"></i></div>
                    <div><p class="font-bold text-sm text-gray-800 dark:text-gray-200 capitalize"><?= $typeText ?></p><p class="text-xs text-gray-400"><?= date('d M, H:i', strtotime($row['created_at'])) ?></p></div>
                </div>
                <span class="font-bold text-sm <?= $color ?>"><?= $isPlus ? '+' : '-' ?> <?= formatRupiah($row['amount']) ?></span>
            </div>
            <?php endwhile; else: ?>
                <p class="text-center text-gray-400 text-sm mt-4">Belum ada transaksi.</p>
            <?php endif; ?>
        </div>
    </div>

    <?php elseif ($page == 'transfer'): ?>
    <div class="p-6">
        <div class="flex items-center gap-4 mb-6"><a href="?page=dashboard" class="text-gray-800 dark:text-white"><i class="fas fa-arrow-left"></i></a><h2 class="text-xl font-bold dark:text-white">Kirim Uang</h2></div>
        <form method="POST" class="bg-white dark:bg-gray-700 p-6 rounded-xl shadow-sm">
            <input type="hidden" name="type" value="transfer"><input type="hidden" name="transaksi" value="1">
            <div class="mb-4"><label class="text-sm text-gray-500 dark:text-gray-300">Tujuan (Username)</label><input type="text" name="description" placeholder="Username Penerima" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg mt-1" required></div>
            <label class="text-sm text-gray-500 dark:text-gray-300">Nominal Transfer</label><input type="number" name="amount" min="100" class="w-full text-3xl font-bold py-4 border-b-2 border-gray-200 dark:border-gray-500 outline-none focus:border-blue-600 mb-6 bg-transparent dark:text-white" placeholder="0" required>
            <button type="submit" class="w-full bg-blue-600 text-white py-4 rounded-xl font-bold shadow-lg shadow-blue-200">Kirim Sekarang</button>
        </form>
    </div>

    <?php elseif ($page == 'profile'): ?>
    <div class="p-6">
        <div class="flex items-center gap-4 mb-6"><a href="?page=dashboard" class="text-gray-800 dark:text-white"><i class="fas fa-arrow-left"></i></a><h2 class="text-xl font-bold dark:text-white">Pengaturan Akun</h2></div>
        
        <div class="flex border-b border-gray-200 dark:border-gray-600 mb-6 text-sm font-medium">
            <button onclick="showTab('info')" class="tab-btn p-3 border-b-2 border-purple-500 text-purple-600 dark:text-purple-400">Info Pribadi</button>
            <button onclick="showTab('security')" class="tab-btn p-3 border-b-2 border-transparent text-gray-500 dark:text-gray-400 ml-4">Keamanan</button>
            <button onclick="showTab('activity')" class="tab-btn p-3 border-b-2 border-transparent text-gray-500 dark:text-gray-400 ml-4">Aktivitas</button>
        </div>

        <div id="tab-info" class="tab-content">
            <div class="text-center mb-6 relative inline-block w-full">
                <div class="relative inline-block">
                    <?php if (!empty($userData['profile_pic']) && file_exists("uploads/" . $userData['profile_pic'])): ?>
                        <img src="uploads/<?= htmlspecialchars($userData['profile_pic']) ?>" class="w-24 h-24 rounded-full mx-auto border-4 border-white shadow-lg object-cover">
                    <?php else: ?>
                        <img src="https://ui-avatars.com/api/?name=<?= urlencode($userData['full_name']) ?>&size=96" class="w-24 h-24 rounded-full mx-auto border-4 border-white shadow-lg">
                    <?php endif; ?>

                    <button onclick="togglePhotoMenu()" class="absolute bottom-0 right-0 bg-white dark:bg-gray-600 rounded-full p-2 shadow-md hover:bg-gray-100 dark:hover:bg-gray-500 transition text-gray-600 dark:text-white">
                        <i class="fas fa-pen text-xs"></i>
                    </button>

                    <div id="photoMenu" class="photo-menu">
                        <button onclick="document.getElementById('uploadInput').click()">Ubah Foto</button>
                        <form method="POST" onsubmit="return confirm('Hapus foto?');">
                            <input type="hidden" name="delete_photo" value="1">
                            <button type="submit" class="text-red-500">Hapus Foto</button>
                        </form>
                    </div>
                </div>
            </div>

            <form method="POST" enctype="multipart/form-data" class="space-y-4 bg-white dark:bg-gray-700 p-4 rounded-xl shadow-sm" id="profileForm">
                <input type="hidden" name="update_profile" value="1">
                
                <input type="file" id="uploadInput" name="profile_pic" accept="image/*" class="hidden" onchange="document.getElementById('profileForm').submit()">

                <label class="text-xs text-gray-500 dark:text-gray-300 uppercase font-bold">Nama Lengkap</label>
                <input type="text" name="full_name" value="<?= htmlspecialchars($userData['full_name']) ?>" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border border-gray-200 dark:border-gray-500" required>
                
                <label class="text-xs text-gray-500 dark:text-gray-300 uppercase font-bold">Tanggal Lahir</label>
                <input type="date" name="tanggal_lahir" value="<?= htmlspecialchars($userData['tanggal_lahir'] ?? '') ?>" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border border-gray-200 dark:border-gray-500" required>
                
                <select name="jenis_kelamin" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border border-gray-200 dark:border-gray-500" required>
                    <option value="">-- Pilih --</option>
                    <option value="Pria" <?= ($userData['jenis_kelamin'] ?? '') == 'Pria' ? 'selected' : '' ?>>Pria</option>
                    <option value="Wanita" <?= ($userData['jenis_kelamin'] ?? '') == 'Wanita' ? 'selected' : '' ?>>Wanita</option>
                </select>
                
                <input type="text" name="nomor_telepon" value="<?= htmlspecialchars($userData['nomor_telepon'] ?? '') ?>" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border border-gray-200 dark:border-gray-500" placeholder="No HP">

                <textarea name="alamat_lengkap" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border border-gray-200 dark:border-gray-500" rows="3"><?= htmlspecialchars($userData['alamat_lengkap'] ?? '') ?></textarea>
                
                <button class="w-full bg-purple-600 text-white py-3 rounded-lg font-bold hover:bg-purple-700 mt-4">Simpan Perubahan</button>
            </form>
        </div>

        <div id="tab-security" class="tab-content hidden">
            <div class="space-y-6">
                <div class="bg-white dark:bg-gray-700 p-4 rounded-xl shadow-sm">
                    <h4 class="font-bold mb-3 dark:text-white">Ubah Email</h4>
                    <form method="POST" class="space-y-3">
                        <input type="email" name="new_email" placeholder="Email Baru" value="<?= htmlspecialchars($userData['email'] ?? '') ?>" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border dark:border-gray-500" required>
                        <input type="password" name="password_verif" placeholder="Password Verifikasi" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border dark:border-gray-500" required>
                        <button type="submit" name="change_email" class="w-full bg-blue-600 text-white py-2 rounded-lg font-bold">Ubah Email</button>
                    </form>
                </div>
                <div class="bg-white dark:bg-gray-700 p-4 rounded-xl shadow-sm">
                    <h4 class="font-bold mb-3 dark:text-white">Ubah Password</h4>
                    <form method="POST" class="space-y-3">
                        <input type="password" name="old_password" placeholder="Password Lama" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border dark:border-gray-500" required>
                        <input type="password" name="new_password" placeholder="Password Baru" class="w-full p-3 bg-gray-50 dark:bg-gray-600 dark:text-white rounded-lg border dark:border-gray-500" required>
                        <button type="submit" name="change_password" class="w-full bg-red-600 text-white py-2 rounded-lg font-bold">Ubah Password</button>
                    </form>
                </div>
            </div>
        </div>

        <div id="tab-activity" class="tab-content hidden">
            <div class="bg-white dark:bg-gray-700 p-4 rounded-xl shadow-sm space-y-3">
                <h4 class="font-bold mb-3 dark:text-white">Histori Login</h4>
                <div class="p-3 border dark:border-gray-500 rounded-lg bg-green-50 dark:bg-green-900">
                    <p class="font-bold text-sm text-green-700 dark:text-green-300">Login Terakhir</p>
                    <p class="text-xs text-gray-500 dark:text-gray-300"><?= date('d M Y, H:i', strtotime($userData['last_login_at'] ?? 'now')) ?></p>
                </div>
            </div>
        </div>
        
        <a href="?page=logout" class="block w-full text-center mt-8 text-red-500 font-bold border border-red-200 dark:border-red-900 p-3 rounded-lg bg-red-50 dark:bg-red-900 hover:bg-red-100">Keluar Aplikasi</a>
    </div>

    <?php elseif ($page == 'topup'): ?>
        <div class="p-6">
            <div class="flex items-center gap-4 mb-6"><a href="?page=dashboard" class="text-gray-800 dark:text-white"><i class="fas fa-arrow-left"></i></a><h2 class="text-xl font-bold dark:text-white">Isi Saldo</h2></div>
            <form method="POST" class="bg-white dark:bg-gray-700 p-6 rounded-xl shadow-sm">
                <input type="hidden" name="type" value="topup"><input type="hidden" name="transaksi" value="1"><input type="hidden" name="description" value="Top Up Saldo">
                <label class="text-sm text-gray-500 dark:text-gray-300">Nominal</label><input type="number" name="amount" min="1000" class="w-full text-3xl font-bold py-4 border-b-2 outline-none mb-4 bg-transparent dark:text-white" placeholder="0" required>
                <button type="submit" class="w-full bg-purple-600 text-white py-4 rounded-xl font-bold shadow-lg">Konfirmasi</button>
            </form>
        </div>
    
    <?php elseif ($page == 'history'): ?>
        <div class="p-6">
            <div class="flex items-center gap-4 mb-6"><a href="?page=dashboard" class="text-gray-800 dark:text-white"><i class="fas fa-arrow-left"></i></a><h2 class="text-xl font-bold dark:text-white">Riwayat</h2></div>
            <div class="space-y-4">
                <?php
                $uid = $_SESSION['user_id'];
                $trx = $conn->query("SELECT * FROM transactions WHERE user_id = $uid OR recipient_id = $uid ORDER BY created_at DESC");
                if ($trx->num_rows > 0):
                    while($row = $trx->fetch_assoc()):
                        $isSender = $row['user_id'] == $uid;
                        $isPlus = ($row['type'] == 'topup') || (!$isSender && $row['recipient_id'] == $uid);
                        $color = $isPlus ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400';
                        $typeText = $isSender ? $row['type'] : 'Transfer Masuk';
                ?>
                <div class="flex justify-between items-center bg-white dark:bg-gray-700 p-3 rounded-xl shadow-sm">
                    <div><p class="font-bold text-sm capitalize dark:text-white"><?= $typeText ?></p><p class="text-[10px] text-gray-400"><?= date('d M, H:i', strtotime($row['created_at'])) ?></p></div>
                    <span class="font-bold text-sm <?= $color ?>"><?= $isPlus ? '+' : '-' ?> <?= formatRupiah($row['amount']) ?></span>
                </div>
                <?php endwhile; else: ?>
                    <p class="text-center text-gray-400">Belum ada riwayat.</p>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div id="qrisModal" class="qr-overlay">
        <div class="bg-white dark:bg-gray-800 p-6 rounded-2xl w-80 text-center relative">
            <button onclick="closeQR()" class="absolute top-4 right-4 text-gray-500"><i class="fas fa-times"></i></button>
            <h3 class="font-bold text-lg mb-4 dark:text-white">Scan QRIS</h3>
            <div class="w-64 h-64 bg-gray-900 mx-auto rounded-lg relative overflow-hidden mb-4"><div class="scan-line"></div></div>
            <form method="POST"><input type="hidden" name="transaksi" value="1"><input type="hidden" name="type" value="payment_qris"><input type="hidden" name="description" value="QRIS"><input type="number" name="amount" min="100" class="w-full p-3 border rounded-lg mb-2 text-center" required><button type="submit" class="w-full bg-purple-600 text-white py-3 rounded-xl font-bold">Bayar</button></form>
        </div>
    </div>

    <?php if (isset($_SESSION['user_id']) && $page != 'login' && $page != 'register'): ?>
    <div class="bottom-nav bg-white dark:bg-gray-800 dark:border-gray-700">
        <a href="?page=dashboard" class="nav-item <?= $page=='dashboard'?'text-purple-600 dark:text-purple-400':'text-gray-400' ?>"><i class="fas fa-home text-xl mb-1"></i><br>Beranda</a>
        <a href="?page=history" class="nav-item <?= $page=='history'?'text-purple-600 dark:text-purple-400':'text-gray-400' ?>"><i class="fas fa-file-alt text-xl mb-1"></i><br>Riwayat</a>
        <a href="?page=profile" class="nav-item <?= $page=='profile'?'text-purple-600 dark:text-purple-400':'text-gray-400' ?>"><i class="fas fa-user text-xl mb-1"></i><br>Akun</a>
    </div>
    <?php endif; ?>

</div>

<script>
    function openQR() { document.getElementById('qrisModal').style.display = 'flex'; }
    function closeQR() { document.getElementById('qrisModal').style.display = 'none'; }
    function toggleDarkMode() {
        const html = document.documentElement;
        html.classList.contains('dark') ? (html.classList.remove('dark'), localStorage.setItem('theme', 'light')) : (html.classList.add('dark'), localStorage.setItem('theme', 'dark'));
    }
    if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark');

    function showTab(tabName) {
        document.querySelectorAll('.tab-content').forEach(tab => tab.classList.add('hidden'));
        document.querySelectorAll('.tab-btn').forEach(btn => {
            btn.classList.remove('border-purple-500', 'text-purple-600', 'dark:text-purple-400');
            btn.classList.add('border-transparent', 'text-gray-500', 'dark:text-gray-400');
        });
        document.getElementById('tab-' + tabName).classList.remove('hidden');
        const activeBtn = document.querySelector(`.tab-btn[onclick*="${tabName}"]`);
        activeBtn.classList.remove('border-transparent', 'text-gray-500', 'dark:text-gray-400');
        activeBtn.classList.add('border-purple-500', 'text-purple-600', 'dark:text-purple-400');
    }
    document.addEventListener('DOMContentLoaded', () => { if(document.getElementById('tab-info')) showTab('info'); });

    // --- TOGGLE MENU FOTO ---
    function togglePhotoMenu() {
        const menu = document.getElementById('photoMenu');
        menu.style.display = menu.style.display === 'block' ? 'none' : 'block';
    }
    // Tutup menu jika klik di luar
    window.onclick = function(event) {
        if (!event.target.closest('.relative.inline-block')) {
            document.getElementById('photoMenu').style.display = 'none';
        }
    }

    let lastBalance = null; 
    function updateLiveBalance() {
        const balanceElement = document.getElementById('liveBalance');
        if (!balanceElement) return;
        fetch('?action=get_live_data').then(r => r.json()).then(data => {
            if (data.status === 'success') {
                balanceElement.innerText = data.formatted_balance;
                if (data.notification && data.notification.type === 'transfer_in') showToast(data.notification.description);
                if (lastBalance !== null && data.raw_balance !== lastBalance) {
                    const card = document.getElementById('balanceCard'); card.classList.add('pulse-update');
                    setTimeout(() => card.classList.remove('pulse-update'), 1000); showToast("Saldo diperbarui!");
                }
                lastBalance = data.raw_balance;
            }
        });
    }
    function showToast(msg) { const t = document.getElementById('live-toast'); t.innerText = msg; t.style.opacity = '1'; t.style.top = '100px'; setTimeout(() => { t.style.opacity = '0'; t.style.top = '20px'; }, 3000); }
    setInterval(updateLiveBalance, 3000);
</script>
</body>
</html>