<?php
// c:\xampp\htdocs\voting_system\api\auth.php
// Authentication API Handler for Blockchain Voting System

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Handle preflight requests
session_start();

// Import required classes
$configPath = __DIR__ . '/../config/database.php';
$cryptoPath = __DIR__ . '/../core/Cryptography.php';
$validatorPath = __DIR__ . '/../core/Validator.php';

if (file_exists($configPath)) {
    require_once($configPath);
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Configuration file not found']);
    exit();
}

if (file_exists($cryptoPath)) {
    require_once($cryptoPath);
}

if (file_exists($validatorPath)) {
    require_once($validatorPath);
}

class AuthHandler {
    private $db;
    private $crypto;
    
    public function __construct() {
        try {
            if (!class_exists('Database')) {
                $this->errorResponse("Database class not found", null, 500);
            }
            
            $database = new Database();
            
            // Try to get connection
            if (method_exists($database, 'getConnection')) {
                $this->db = $database->getConnection();
            } elseif (method_exists($database, 'connect')) {
                $this->db = $database->connect();
            } else {
                $this->errorResponse("Database connection method not found", null, 500);
            }
            
            if (!$this->db) {
                $this->errorResponse("Failed to establish database connection", null, 500);
            }
            
            // Initialize cryptography if available
            if (class_exists('Cryptography')) {
                $this->crypto = new Cryptography();
            }
        } catch (Exception $e) {
            $this->errorResponse("Database connection failed: " . $e->getMessage(), null, 500);
        }
    }

    private function getTableColumns(string $table): array {
        static $cache = [];

        $tableKey = strtolower($table);
        if (array_key_exists($tableKey, $cache)) {
            return $cache[$tableKey];
        }

        try {
            $stmt = $this->db->query('SHOW COLUMNS FROM `' . $table . '`');
            $columns = [];

            if ($stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    $columnName = strtolower((string)($column['Field'] ?? ''));
                    if ($columnName !== '') {
                        $columns[$columnName] = true;
                    }
                }
            }

            $cache[$tableKey] = $columns;
        } catch (Throwable $e) {
            $cache[$tableKey] = [];
        }

        return $cache[$tableKey];
    }

    private function hasColumn(string $table, string $column): bool {
        $columns = $this->getTableColumns($table);
        return isset($columns[strtolower($column)]);
    }
    
    public function handleRequest() {
        $action = $_GET['action'] ?? '';
        
        switch ($action) {
            case 'register':
                $this->register();
                break;
            case 'login':
                $this->login();
                break;
            case 'logout':
                $this->logout();
                break;
            case 'check_session':
                $this->checkSession();
                break;
            case 'verify_voter':
                $this->verifyVoter();
                break;
            default:
                $this->errorResponse("Invalid action", null, 400);
        }
    }
    
    private function register() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->errorResponse("Method not allowed", null, 405);
            return;
        }
        
        // Get JSON data
        $data = json_decode(file_get_contents("php://input"), true);
        
        if (!$data) {
            $this->errorResponse("Invalid JSON data", null, 400);
            return;
        }
        
        // Validate input
        $validation = $this->validateRegistration($data);
        if (!$validation['is_valid']) {
            $this->errorResponse("Validation failed", $validation['errors'], 400);
            return;
        }
        
        // Sanitize data
        $data = $this->sanitizeData($data);
        
        try {
            // Check if email already exists
            $query = "SELECT voter_id FROM voters WHERE email = :email";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":email", $data['email']);
            $stmt->execute();
            
            if ($stmt->rowCount() > 0) {
                $this->errorResponse("Email already registered", ['email' => 'Email is already registered'], 400);
                return;
            }
            
            // Check if national ID already exists
            $national_id_hash = hash('sha256', $data['national_id']);
            $query = "SELECT voter_id FROM voters WHERE national_id_hash = :national_id_hash";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":national_id_hash", $national_id_hash);
            $stmt->execute();
            
            if ($stmt->rowCount() > 0) {
                $this->errorResponse("National ID already registered", ['national_id' => 'National ID is already registered'], 400);
                return;
            }
            
            // Generate voter ID
            $voter_id = "VOTER" . strtoupper(substr(md5(time() . $data['email']), 0, 8));
            
            // Hash password
            $password_hash = password_hash($data['password'], PASSWORD_BCRYPT);
            
            // Generate key pair for voter (simplified)
            $public_key = bin2hex(random_bytes(32));
            $private_key = bin2hex(random_bytes(64));

            $voterColumns = $this->getTableColumns('voters');
            if (empty($voterColumns)) {
                $this->errorResponse("Voters table not found", null, 500);
                return;
            }

            $insertColumns = [];
            $placeholders = [];
            $bindings = [];

            $addColumn = function (string $column, $value) use (&$insertColumns, &$placeholders, &$bindings, $voterColumns): void {
                $normalizedColumn = strtolower($column);
                if (!isset($voterColumns[$normalizedColumn])) {
                    return;
                }

                $placeholder = ':' . $normalizedColumn;
                $insertColumns[] = '`' . $column . '`';
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = $value;
            };

            $addColumn('voter_id', $voter_id);
            $addColumn('national_id_hash', $national_id_hash);
            $addColumn('full_name', $data['full_name']);
            $addColumn('email', $data['email']);
            $addColumn('password_hash', $password_hash);
            $addColumn('public_key', $public_key);
            $addColumn('phone', $data['phone'] ?? '');

            $dob = !empty($data['dob']) ? $data['dob'] : null;
            $addColumn('dob', $dob);
            $addColumn('date_of_birth', $dob);

            $addColumn('address', $data['address'] ?? '');
            $addColumn('city', $data['city'] ?? '');
            $addColumn('constituency', $data['city'] ?? '');
            $addColumn('state', $data['state'] ?? '');
            $addColumn('zip', $data['zip'] ?? '');

            $addColumn('is_verified', 0);
            $addColumn('admin_verified', 0);
            $addColumn('has_voted', 0);
            $addColumn('user_type', 'voter');
            $addColumn('registration_status', 'pending');
            $addColumn('verification_status', 'pending');
            $addColumn('registered_at', date('Y-m-d H:i:s'));
            $addColumn('created_at', date('Y-m-d H:i:s'));
            $addColumn('updated_at', date('Y-m-d H:i:s'));

            if (empty($insertColumns)) {
                $this->errorResponse("Voters table schema is not supported", null, 500);
                return;
            }

            $query = 'INSERT INTO voters (' . implode(', ', $insertColumns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $stmt = $this->db->prepare($query);
            foreach ($bindings as $placeholder => $value) {
                $stmt->bindValue($placeholder, $value);
            }
            
            if ($stmt->execute()) {
                // Log the action
                $this->logAudit($voter_id, "REGISTRATION", "New voter registered: " . $data['email']);
                
                // Return success response
                $this->successResponse([
                    "message" => "Registration successful",
                    "voter_id" => $voter_id,
                    "next_step" => "Please wait for admin verification"
                ]);
            } else {
                $this->errorResponse("Registration failed", null, 500);
            }
            
        } catch (PDOException $e) {
            error_log("Registration error: " . $e->getMessage());
            $this->errorResponse("Database error occurred", null, 500);
        }
    }
    
    private function login() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->errorResponse("Method not allowed", null, 405);
            return;
        }
        
        $data = json_decode(file_get_contents("php://input"), true);
        
        // Support both 'email' (voter) and 'username' (admin) parameters
        $email = $data['email'] ?? $data['username'] ?? null;
        $password = $data['password'] ?? null;
        
        if (!isset($email) || !isset($password)) {
            $this->errorResponse("Missing email/username or password", null, 400);
            return;
        }
        
        try {
            $query = "SELECT * FROM voters WHERE email = :email";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":email", $email);
            $stmt->execute();
            
            if ($stmt->rowCount() === 0) {
                $this->errorResponse("Invalid email or password", null, 401);
                return;
            }
            
            $voter = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // Verify password
            if (!password_verify($password, $voter['password_hash'])) {
                $this->errorResponse("Invalid email or password", null, 401);
                return;
            }
            
            // Determine user type
            // If logged in with 'username' parameter and voter is flagged as admin, treat as admin.
            // Otherwise treat as voter.
            $is_admin = isset($data['username']) && (
                (int)($voter['admin_verified'] ?? 0) === 1
                || strtolower((string)($voter['user_type'] ?? '')) === 'admin'
            );
            $user_type = $is_admin ? 'admin' : 'voter';

            $hasVoted = $this->normalizeBoolean($voter['has_voted'] ?? 0);
            $isVerified = $this->determineVoterVerificationStatus($voter);
            $registrationStatus = $this->determineRegistrationStatus($voter);
            
            // Set session
            $_SESSION['voter_id'] = $voter['voter_id'];
            $_SESSION['email'] = $voter['email'] ?? $email;
            $_SESSION['full_name'] = $voter['full_name'] ?? '';
            $_SESSION['user_type'] = $user_type;
            $_SESSION['has_voted'] = $hasVoted ? 1 : 0;
            $_SESSION['is_verified'] = $isVerified ? 1 : 0;
            $_SESSION['registration_status'] = $registrationStatus;
            
            // Set admin-specific session variables if admin
            if ($is_admin) {
                $_SESSION['admin_id'] = $voter['voter_id'];
                $_SESSION['admin_username'] = $voter['email'] ?? $email;
                $_SESSION['admin_role'] = 'super_admin'; // Default role for admin users
            }
            
            // Log the action
            $this->logAudit($voter['voter_id'], "LOGIN", "User logged in as " . $user_type);
            
            $response_data = [
                "message" => "Login successful",
                "voter_id" => $voter['voter_id'],
                "email" => $voter['email'] ?? $email,
                "full_name" => $voter['full_name'] ?? '',
                "user_type" => $user_type,
                "username" => $voter['email'] ?? $email,
                "has_voted" => $hasVoted,
                "is_verified" => $isVerified,
                "registration_status" => $registrationStatus
            ];
            
            // Add admin-specific data if admin
            if ($is_admin) {
                $response_data["role"] = 'super_admin';
                $response_data["admin_role"] = 'super_admin';
            }
            
            $this->successResponse($response_data);
            
        } catch (PDOException $e) {
            error_log("Login error: " . $e->getMessage());
            $this->errorResponse("Database error occurred", null, 500);
        }
    }
    
    private function logout() {
        if (isset($_SESSION['voter_id'])) {
            $voter_id = $_SESSION['voter_id'];
            $this->logAudit($voter_id, "LOGOUT", "User logged out");
        }
        
        session_destroy();
        $this->successResponse(["message" => "Logged out successfully"]);
    }
    
    private function checkSession() {
        if (isset($_SESSION['admin_id'])) {
            $this->successResponse([
                "admin_id" => $_SESSION['admin_id'],
                "username" => $_SESSION['admin_username'],
                "admin_role" => $_SESSION['admin_role'],
                "user_type" => 'admin'
            ]);
        } elseif (isset($_SESSION['voter_id'])) {
            $voter = $this->getVoterById((string)$_SESSION['voter_id']);
            $hasVoted = $voter ? $this->normalizeBoolean($voter['has_voted'] ?? 0) : $this->normalizeBoolean($_SESSION['has_voted'] ?? 0);
            $isVerified = $voter ? $this->determineVoterVerificationStatus($voter) : $this->normalizeBoolean($_SESSION['is_verified'] ?? 0);
            $registrationStatus = $voter ? $this->determineRegistrationStatus($voter) : (string)($_SESSION['registration_status'] ?? ($isVerified ? 'verified' : 'pending'));

            $_SESSION['has_voted'] = $hasVoted ? 1 : 0;
            $_SESSION['is_verified'] = $isVerified ? 1 : 0;
            $_SESSION['registration_status'] = $registrationStatus;

            $this->successResponse([
                "voter_id" => $_SESSION['voter_id'],
                "email" => $_SESSION['email'] ?? ($voter['email'] ?? null),
                "full_name" => $_SESSION['full_name'] ?? ($voter['full_name'] ?? null),
                "user_type" => $_SESSION['user_type'] ?? 'voter',
                "has_voted" => $hasVoted,
                "is_verified" => $isVerified,
                "registration_status" => $registrationStatus
            ]);
        } else {
            $this->errorResponse("Not authenticated", null, 401);
        }
    }

    private function normalizeBoolean($value) {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return ((int)$value) === 1;
        }

        $stringValue = strtolower(trim((string)$value));
        return in_array($stringValue, ['1', 'true', 'yes', 'on'], true);
    }

    private function determineVoterVerificationStatus(array $voter) {
        if ($this->normalizeBoolean($voter['admin_verified'] ?? 0)) {
            return true;
        }

        if ($this->normalizeBoolean($voter['is_verified'] ?? 0)) {
            return true;
        }

        $registrationStatus = strtolower(trim((string)($voter['registration_status'] ?? '')));
        if (in_array($registrationStatus, ['verified', 'approved'], true)) {
            return true;
        }

        $verificationStatus = strtolower(trim((string)($voter['verification_status'] ?? '')));
        if (in_array($verificationStatus, ['verified', 'approved'], true)) {
            return true;
        }

        return false;
    }

    private function determineRegistrationStatus(array $voter) {
        $registrationStatus = trim((string)($voter['registration_status'] ?? ''));
        if ($registrationStatus !== '') {
            return $registrationStatus;
        }

        if ($this->determineVoterVerificationStatus($voter)) {
            return 'verified';
        }

        return 'pending';
    }

    private function getVoterById($voterId) {
        try {
            $query = "SELECT * FROM voters WHERE voter_id = :voter_id LIMIT 1";
            $stmt = $this->db->prepare($query);
            $stmt->bindValue(":voter_id", $voterId);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (PDOException $e) {
            error_log("Get voter by ID error: " . $e->getMessage());
            return null;
        }
    }
    
    private function validateRegistration($data) {
        $errors = [];
        
        // Full name validation
        if (empty($data['full_name'])) {
            $errors['full_name'] = 'Full name is required';
        } elseif (strlen($data['full_name']) < 3) {
            $errors['full_name'] = 'Full name must be at least 3 characters';
        }
        
        // Email validation
        if (empty($data['email'])) {
            $errors['email'] = 'Email is required';
        } elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Invalid email format';
        }
        
        // National ID validation
        if (empty($data['national_id'])) {
            $errors['national_id'] = 'National ID is required';
        } elseif (strlen($data['national_id']) < 5) {
            $errors['national_id'] = 'National ID must be at least 5 characters';
        }
        
        // Password validation
        if (empty($data['password'])) {
            $errors['password'] = 'Password is required';
        } elseif (strlen($data['password']) < 8) {
            $errors['password'] = 'Password must be at least 8 characters';
        }
        
        // Confirm password validation
        if (empty($data['confirm_password'])) {
            $errors['confirm_password'] = 'Confirm password is required';
        } elseif ($data['password'] !== $data['confirm_password']) {
            $errors['confirm_password'] = 'Passwords do not match';
        }
        
        return [
            'is_valid' => empty($errors),
            'errors' => $errors
        ];
    }
    
    private function sanitizeData($data) {
        return [
            'full_name' => htmlspecialchars($data['full_name'] ?? '', ENT_QUOTES, 'UTF-8'),
            'email' => filter_var($data['email'] ?? '', FILTER_SANITIZE_EMAIL),
            'national_id' => htmlspecialchars($data['national_id'] ?? '', ENT_QUOTES, 'UTF-8'),
            'password' => $data['password'] ?? '',
            'phone' => htmlspecialchars($data['phone'] ?? '', ENT_QUOTES, 'UTF-8'),
            'dob' => $data['dob'] ?? '',
            'address' => htmlspecialchars($data['address'] ?? '', ENT_QUOTES, 'UTF-8'),
            'city' => htmlspecialchars($data['city'] ?? '', ENT_QUOTES, 'UTF-8'),
            'state' => htmlspecialchars($data['state'] ?? '', ENT_QUOTES, 'UTF-8'),
            'zip' => htmlspecialchars($data['zip'] ?? '', ENT_QUOTES, 'UTF-8')
        ];
    }
    
    private function logAudit($voter_id, $action, $details) {
        try {
            $query = "INSERT INTO audit_logs (voter_id, action, details, timestamp) 
                     VALUES (:voter_id, :action, :details, NOW())";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":voter_id", $voter_id);
            $stmt->bindParam(":action", $action);
            $stmt->bindParam(":details", $details);
            $stmt->execute();
        } catch (PDOException $e) {
            error_log("Audit log error: " . $e->getMessage());
        }
    }
    
    private function successResponse($data) {
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'data' => $data
        ]);
        exit();
    }
    
    private function errorResponse($message, $errors = null, $statusCode = 400) {
        http_response_code($statusCode);
        $response = [
            'success' => false,
            'error' => $message
        ];
        
        if ($errors) {
            $response['errors'] = $errors;
        }
        
        echo json_encode($response);
        exit();
    }
    
    private function verifyVoter() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->errorResponse("Method not allowed", null, 405);
            return;
        }
        
        // Check if user is admin
        if (!isset($_SESSION['user_type']) || $_SESSION['user_type'] !== 'admin') {
            $this->errorResponse("Unauthorized: Admin access required", null, 403);
            return;
        }
        
        $data = json_decode(file_get_contents("php://input"), true);
        
        if (!isset($data['voter_id'])) {
            $this->errorResponse("Missing voter_id", null, 400);
            return;
        }
        
        try {
            $voterId = (string)$data['voter_id'];
            $existingVoter = $this->getVoterById($voterId);
            if (!$existingVoter) {
                $this->errorResponse("Voter not found", null, 404);
                return;
            }

            $setClauses = [];
            if (array_key_exists('admin_verified', $existingVoter)) {
                $setClauses[] = "admin_verified = 1";
            }
            if (array_key_exists('is_verified', $existingVoter)) {
                $setClauses[] = "is_verified = 1";
            }
            if (array_key_exists('registration_status', $existingVoter)) {
                $setClauses[] = "registration_status = 'verified'";
            }
            if (array_key_exists('verification_status', $existingVoter)) {
                $setClauses[] = "verification_status = 'verified'";
            }
            if (array_key_exists('updated_at', $existingVoter)) {
                $setClauses[] = "updated_at = NOW()";
            }

            if (empty($setClauses)) {
                $this->errorResponse("Voter table does not support verification fields", null, 500);
                return;
            }

            $query = "UPDATE voters SET " . implode(", ", $setClauses) . " WHERE voter_id = :voter_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindValue(":voter_id", $voterId);
            $stmt->execute();
            
            // Log the action
            $this->logAudit($voterId, "VERIFY", "Voter verified by admin");
            
            $this->successResponse([
                "message" => "Voter verified successfully",
                "voter_id" => $voterId
            ]);
            
        } catch (PDOException $e) {
            error_log("Voter verification error: " . $e->getMessage());
            $this->errorResponse("Database error occurred", null, 500);
        }
    }
}

// Handle the request
$auth = new AuthHandler();
$auth->handleRequest();
?>
