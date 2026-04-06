<?php
// c:\xampp\htdocs\voting_system\api\blocks.php
// Blockchain API Handler for Blockchain Voting System

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once(__DIR__ . '/../config/database.php');
require_once(__DIR__ . '/../core/Blockchain.php');

class BlocksAPI {
    private $db;
    private $blockchain;

    public function __construct() {
        try {
            $database = new Database();
            $this->db = $database->connect();
            $this->blockchain = new Blockchain();
        } catch (Exception $e) {
            $this->errorResponse("Database connection failed: " . $e->getMessage(), null, 500);
        }
    }

    private function tableExists($table) {
        try {
            $stmt = $this->db->prepare("SHOW TABLES LIKE :table_name");
            $stmt->bindValue(":table_name", $table);
            $stmt->execute();
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function getSyntheticBlocks() {
        if (!$this->tableExists('votes')) {
            return [];
        }

        $query = "
            SELECT
                DATE_FORMAT(submitted_at, '%Y-%m-%d %H:00:00') AS bucket_start,
                COUNT(*) AS tx_count,
                MAX(submitted_at) AS max_time,
                MAX(vote_hash) AS last_hash
            FROM votes
            GROUP BY bucket_start
            ORDER BY bucket_start ASC
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $blocks = [];
        $previousHash = '0';
        $index = 1;

        foreach ($rows as $row) {
            $bucketStart = $row['bucket_start'];
            $bucketEnd = date('Y-m-d H:i:s', strtotime($bucketStart . ' +1 hour'));
            $txCount = (int)($row['tx_count'] ?? 0);
            $lastHash = (string)($row['last_hash'] ?? '');
            $merkleRoot = hash('sha256', $lastHash . '|' . $txCount);
            $blockHash = hash('sha256', $index . '|' . $bucketStart . '|' . $txCount . '|' . $previousHash . '|' . $lastHash);

            $blocks[] = [
                'block_id' => $index,
                'block_hash' => $blockHash,
                'previous_hash' => $previousHash,
                'merkle_root' => $merkleRoot,
                'timestamp' => $row['max_time'] ?? $bucketStart,
                'nonce' => 0,
                'difficulty' => 0,
                'transactions_count' => $txCount,
                'synthetic' => true,
                'bucket_start' => $bucketStart,
                'bucket_end' => $bucketEnd
            ];

            $previousHash = $blockHash;
            $index++;
        }

        return $blocks;
    }

    public function handleRequest() {
        $action = $_GET['action'] ?? 'get_blocks';

        switch ($action) {
            case 'get_blocks':
                $this->getBlocks();
                break;
            case 'validate':
                $this->validateChain();
                break;
            case 'get_block':
                $this->getBlock();
                break;
            default:
                $this->errorResponse("Invalid action", null, 400);
        }
    }

    private function getBlocks() {
        try {
            if ($this->tableExists('blockchain_blocks')) {
                $query = "SELECT * FROM blockchain_blocks ORDER BY block_id DESC LIMIT 50";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $blocks = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $syntheticBlocks = $this->getSyntheticBlocks();
                $blocks = array_reverse(array_slice($syntheticBlocks, -50));
            }

            $this->successResponse($blocks);
        } catch (PDOException $e) {
            error_log("Get blocks error: " . $e->getMessage());
            $this->errorResponse("Database error", null, 500);
        }
    }

    private function validateChain() {
        try {
            if ($this->tableExists('blockchain_blocks')) {
                $isValid = $this->blockchain->validateChain();
                $query = "SELECT COUNT(*) as count FROM blockchain_blocks";
                $stmt = $this->db->prepare($query);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                $blockCount = (int)($result['count'] ?? 0);
            } else {
                $blocks = $this->getSyntheticBlocks();
                $isValid = true;

                for ($i = 1; $i < count($blocks); $i++) {
                    if (($blocks[$i]['previous_hash'] ?? '') !== ($blocks[$i - 1]['block_hash'] ?? '')) {
                        $isValid = false;
                        break;
                    }
                }

                $blockCount = count($blocks);
            }

            $this->successResponse([
                "valid" => $isValid,
                "block_count" => $blockCount,
                "message" => $isValid ? "Blockchain is valid" : "Blockchain validation failed"
            ]);
        } catch (Exception $e) {
            error_log("Validate chain error: " . $e->getMessage());
            $this->errorResponse("Validation error", null, 500);
        }
    }

    private function getBlock() {
        $hash = $_GET['hash'] ?? null;

        if (!$hash) {
            $this->errorResponse("Block hash required", null, 400);
            return;
        }

        try {
            if ($this->tableExists('blockchain_blocks')) {
                $query = "SELECT * FROM blockchain_blocks WHERE block_hash = :hash";
                $stmt = $this->db->prepare($query);
                $stmt->bindParam(":hash", $hash);
                $stmt->execute();

                $block = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$block) {
                    $this->errorResponse("Block not found", null, 404);
                    return;
                }

                $transactions = [];
                if ($this->tableExists('transactions')) {
                    $query = "SELECT * FROM transactions WHERE block_hash = :hash ORDER BY timestamp ASC";
                    $stmt = $this->db->prepare($query);
                    $stmt->bindParam(":hash", $hash);
                    $stmt->execute();
                    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }

                $block['transactions'] = $transactions;
                $this->successResponse($block);
                return;
            }

            $blocks = $this->getSyntheticBlocks();
            $block = null;
            foreach ($blocks as $entry) {
                if (($entry['block_hash'] ?? '') === $hash) {
                    $block = $entry;
                    break;
                }
            }

            if (!$block) {
                $this->errorResponse("Block not found", null, 404);
                return;
            }

            $transactions = [];
            if ($this->tableExists('votes')) {
                $query = "
                    SELECT
                        v.id AS transaction_id,
                        v.vote_uid,
                        v.vote_hash,
                        v.election_id,
                        v.candidate_id,
                        v.position_id,
                        v.submitted_at AS timestamp
                    FROM votes v
                    WHERE v.submitted_at >= :bucket_start
                      AND v.submitted_at < :bucket_end
                    ORDER BY v.submitted_at ASC
                ";
                $stmt = $this->db->prepare($query);
                $stmt->bindValue(":bucket_start", $block['bucket_start']);
                $stmt->bindValue(":bucket_end", $block['bucket_end']);
                $stmt->execute();
                $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            $block['transactions'] = $transactions;
            $this->successResponse($block);
        } catch (PDOException $e) {
            error_log("Get block error: " . $e->getMessage());
            $this->errorResponse("Database error", null, 500);
        }
    }

    private function successResponse($data) {
        echo json_encode([
            "success" => true,
            "data" => $data
        ], JSON_PRETTY_PRINT);
    }

    private function errorResponse($message, $errors = null, $code = 400) {
        http_response_code($code);
        $response = [
            "success" => false,
            "error" => $message
        ];

        if ($errors) {
            $response["errors"] = $errors;
        }

        echo json_encode($response, JSON_PRETTY_PRINT);
    }
}

// Handle the request
if ($_SERVER['REQUEST_METHOD'] === 'GET' || $_SERVER['REQUEST_METHOD'] === 'POST') {
    $api = new BlocksAPI();
    $api->handleRequest();
} else {
    http_response_code(405);
    echo json_encode([
        "success" => false,
        "error" => "Method not allowed"
    ], JSON_PRETTY_PRINT);
}
?>
