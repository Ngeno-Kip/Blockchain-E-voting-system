<?php
require 'config/database.php';

try {
    $pdo = (new Database())->connect();

    // Check if there are any admin users
    $stmt = $pdo->query("SELECT voter_id, full_name, email, admin_verified FROM voters WHERE admin_verified = 1");
    $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "Current admin users:\n";
    if (count($admins) > 0) {
        foreach ($admins as $admin) {
            echo "- {$admin['voter_id']}: {$admin['full_name']} ({$admin['email']})\n";
        }
    } else {
        echo "No admin users found. Creating a test admin user...\n";

        // Create a test admin user
        $voter_id = "ADMIN001";
        $email = "admin@voting.com";
        $password_hash = password_hash("admin123", PASSWORD_BCRYPT);
        $national_id_hash = hash('sha256', 'ADMIN123456');

        $stmt = $pdo->prepare("
            INSERT INTO voters (
                voter_id, national_id_hash, full_name, email, password_hash,
                phone, date_of_birth, address, constituency,
                registration_status, admin_verified
            ) VALUES (
                ?, ?, 'System Administrator', ?, ?,
                '1234567890', '1980-01-01', 'Admin Office', 'Central',
                'verified', 1
            )
        ");

        $stmt->execute([$voter_id, $national_id_hash, $email, $password_hash]);
        echo "Test admin user created!\n";
        echo "Email: admin@voting.com\n";
        echo "Password: admin123\n";
    }

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>