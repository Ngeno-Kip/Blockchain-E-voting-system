<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Cryptography.php';

class Blockchain {
    private $db;
    private $crypto;
    private $difficulty = 4; // Number of leading zeros required in hash
    
    public function __construct() {
        $this->db = (new Database())->connect();
        $this->crypto = new Cryptography();
    }
    
    // Create genesis block (first block in chain)
    public function createGenesisBlock($election_id) {
        $genesis_data = json_encode([
            "message" => "Genesis Block for Election " . $election_id,
            "timestamp" => time(),
            "election_id" => $election_id
        ]);
        
        $block = [
            "index" => 0,
            "timestamp" => time(),
            "data" => $genesis_data,
            "merkle_root" => $this->crypto->hash($genesis_data),
            "previous_hash" => "0",
            "nonce" => 0
        ];
        
        $block["hash"] = $this->calculateHash($block);
        
        return $this->saveBlock($block);
    }
    
    // Add a new block to the chain
    public function addBlock($transactions, $election_id) {
        // Get last block
        $last_block = $this->getLastBlock();
        
        if (!$last_block) {
            // Create genesis block if chain is empty
            $last_block = $this->createGenesisBlock($election_id);
        }
        
        // Create merkle tree from transactions
        $merkle_root = $this->buildMerkleTree($transactions);
        
        $new_block = [
            "index" => $last_block["index"] + 1,
            "timestamp" => time(),
            "transactions" => $transactions,
            "previous_hash" => $last_block["hash"],
            "nonce" => 0,
            "merkle_root" => $merkle_root
        ];
        
        // Mine the block (proof of work)
        $new_block = $this->mineBlock($new_block);
        
        // Save block and transactions
        if ($this->saveBlock($new_block)) {
            foreach ($transactions as $transaction) {
                $this->saveTransaction($transaction, $new_block["hash"]);
            }
            return $new_block;
        }
        
        return false;
    }
    
    // Proof of Work: Find nonce that creates hash with required difficulty
    private function mineBlock($block) {
        while (true) {
            $block["nonce"]++;
            $hash = $this->calculateHash($block);
            
            if (substr($hash, 0, $this->difficulty) === str_repeat("0", $this->difficulty)) {
                $block["hash"] = $hash;
                return $block;
            }
        }
    }
    
    // Calculate hash for a block
    private function calculateHash($block) {
        $block_string = json_encode([
            $block["index"] ?? 0,
            $block["timestamp"] ?? time(),
            $block["merkle_root"] ?? $this->crypto->hash($block["data"] ?? "empty"),
            $block["previous_hash"] ?? "0",
            $block["nonce"] ?? 0
        ]);
        
        return hash("sha256", $block_string);
    }
    
    // Build Merkle Tree from transactions
    private function buildMerkleTree($transactions) {
        if (count($transactions) === 0) {
            return $this->crypto->hash("empty");
        }
        
        $hashes = [];
        foreach ($transactions as $tx) {
            $hashes[] = $this->crypto->hash(json_encode($tx));
        }
        
        while (count($hashes) > 1) {
            $new_level = [];
            for ($i = 0; $i < count($hashes); $i += 2) {
                if ($i + 1 < count($hashes)) {
                    $new_level[] = $this->crypto->hash($hashes[$i] . $hashes[$i + 1]);
                } else {
                    $new_level[] = $this->crypto->hash($hashes[$i] . $hashes[$i]);
                }
            }
            $hashes = $new_level;
        }
        
        return $hashes[0];
    }
    
    // Validate the entire blockchain
    public function validateChain() {
        $blocks = $this->getAllBlocks();
        
        for ($i = 1; $i < count($blocks); $i++) {
            $current_block = $blocks[$i];
            $previous_block = $blocks[$i - 1];
            
            // Check if current block hash is valid
            if ($current_block["hash"] !== $this->calculateHash($current_block)) {
                return false;
            }
            
            // Check if previous hash matches
            if ($current_block["previous_hash"] !== $previous_block["hash"]) {
                return false;
            }
            
            // Check proof of work
            if (substr($current_block["hash"], 0, $this->difficulty) !== str_repeat("0", $this->difficulty)) {
                return false;
            }
        }
        
        return true;
    }
    
    // Database methods
    private function saveBlock($block) {
        try {
            $query = "INSERT INTO blockchain_blocks (block_hash, previous_hash, merkle_root, timestamp, nonce, transactions_count) 
                     VALUES (:hash, :prev_hash, :merkle_root, :timestamp, :nonce, :tx_count)";
            
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":hash", $block["hash"]);
            $stmt->bindParam(":prev_hash", $block["previous_hash"]);
            $stmt->bindParam(":merkle_root", $block["merkle_root"]);
            $stmt->bindValue(":timestamp", date('Y-m-d H:i:s', $block["timestamp"]));
            $stmt->bindParam(":nonce", $block["nonce"]);
            $stmt->bindValue(":tx_count", count($block["transactions"] ?? []));
            
            return $stmt->execute();
        } catch(PDOException $e) {
            error_log("Save block error: " . $e->getMessage());
            return false;
        }
    }
    
    private function saveTransaction($transaction, $block_hash) {
        try {
            $query = "INSERT INTO transactions (transaction_id, block_hash, voter_id_hash, encrypted_vote, digital_signature) 
                     VALUES (:tx_id, :block_hash, :voter_hash, :encrypted_vote, :signature)";
            
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(":tx_id", $transaction["transaction_id"]);
            $stmt->bindParam(":block_hash", $block_hash);
            $stmt->bindParam(":voter_hash", $transaction["voter_id_hash"]);
            $stmt->bindParam(":encrypted_vote", $transaction["encrypted_vote"]);
            $stmt->bindParam(":signature", $transaction["digital_signature"]);
            
            return $stmt->execute();
        } catch(PDOException $e) {
            error_log("Save transaction error: " . $e->getMessage());
            return false;
        }
    }
    
    private function getLastBlock() {
        try {
            $query = "SELECT * FROM blockchain_blocks ORDER BY block_id DESC LIMIT 1";
            $stmt = $this->db->prepare($query);
            $stmt->execute();
            
            return $stmt->fetch(PDO::FETCH_ASSOC);
        } catch(PDOException $e) {
            error_log("Get last block error: " . $e->getMessage());
            return false;
        }
    }
    
    private function getAllBlocks() {
        try {
            $query = "SELECT * FROM blockchain_blocks ORDER BY block_id ASC";
            $stmt = $this->db->prepare($query);
            $stmt->execute();
            
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch(PDOException $e) {
            error_log("Get all blocks error: " . $e->getMessage());
            return [];
        }
    }
}
?>
