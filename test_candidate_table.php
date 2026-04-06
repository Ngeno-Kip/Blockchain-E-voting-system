<?php
require 'config/database.php';

try {
    $pdo = (new Database())->connect();
    echo "Database connected successfully\n";

    // Check if candidate_registrations table exists
    $stmt = $pdo->query("SHOW TABLES LIKE 'candidate_registrations'");
    $tableExists = $stmt->rowCount() > 0;

    if ($tableExists) {
        echo "candidate_registrations table exists\n";

        // Try to select from it
        $stmt = $pdo->query("SELECT COUNT(*) as count FROM candidate_registrations");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        echo "Records in table: " . $result['count'] . "\n";

        // Try the actual query from the API
        $stmt = $pdo->prepare("SELECT * FROM candidate_registrations WHERE 1=1 ORDER BY created_at DESC");
        $stmt->execute();
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo "Query executed successfully, found " . count($candidates) . " candidates\n";

    } else {
        echo "candidate_registrations table does NOT exist\n";

        // Create the table
        echo "Creating candidate_registrations table...\n";
        $sql = "
        CREATE TABLE IF NOT EXISTS candidate_registrations (
            candidate_id VARCHAR(50) PRIMARY KEY,
            full_name VARCHAR(255) NOT NULL,
            email VARCHAR(255) UNIQUE NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            phone VARCHAR(20) NOT NULL UNIQUE,
            date_of_birth DATE NOT NULL,
            party VARCHAR(100) NOT NULL,
            has_bsc_degree BOOLEAN NOT NULL DEFAULT FALSE,
            good_conduct BOOLEAN NOT NULL DEFAULT FALSE,
            campaign_vision TEXT,
            experience TEXT,
            registration_fee DECIMAL(10, 2) DEFAULT 5.00,
            payment_status ENUM('pending', 'completed', 'failed', 'cancelled') DEFAULT 'pending',
            verification_status ENUM('pending', 'verified', 'rejected') DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_email (email),
            INDEX idx_phone (phone),
            INDEX idx_payment_status (payment_status),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ";

        $pdo->exec($sql);
        echo "Table created successfully!\n";
    }

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>