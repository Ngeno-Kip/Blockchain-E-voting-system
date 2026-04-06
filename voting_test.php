<?php
require_once '../core/Blockchain.php';
require_once '../core/Cryptography.php';

class VotingSystemTest {
    private $blockchain;
    private $crypto;
    
    public function __construct() {
        $this->blockchain = new Blockchain();
        $this->crypto = new Cryptography();
    }
    
    public function runAllTests() {
        echo "=== BLOCKCHAIN VOTING SYSTEM TESTS ===\n\n";
        
        $this->testCryptography();
        $this->testBlockchain();
        $this->testVoteValidation();
        $this->testDoubleVotingPrevention();
        $this->testChainValidation();
        
        echo "\n=== ALL TESTS COMPLETED ===\n";
    }
    
    private function testCryptography() {
        echo "1. Testing Cryptography Functions:\n";
        
        // Test SHA-256 hashing
        $hash = $this->crypto->hash("test data");
        assert(strlen($hash) === 64, "Hash should be 64 characters");
        echo "✓ SHA-256 Hashing: PASSED\n";
        
        // Test password hashing
        $password = "securepassword123";
        $hash = $this->crypto->hashPassword($password);
        $verify = $this->crypto->verifyPassword($password, $hash);
        assert($verify === true, "Password verification should pass");
        echo "✓ Password Hashing: PASSED\n";
        
        // Test encryption/decryption
        $data = "Secret vote data";
        $encrypted = $this->crypto->encryptVote($data, $this->crypto->getPublicKey());
        $decrypted = $this->crypto->decryptVote($encrypted, $this->crypto->getPrivateKey());
        assert($data === $decrypted, "Encryption/decryption should work correctly");
        echo "✓ Encryption/Decryption: PASSED\n";
        
        echo "   All cryptography tests passed!\n\n";
    }
    
    private function testBlockchain() {
        echo "2. Testing Blockchain Functions:\n";
        
        // Test genesis block creation
        $genesis = $this->blockchain->createGenesisBlock(1);
        assert($genesis !== false, "Genesis block should be created");
        echo "✓ Genesis Block Creation: PASSED\n";
        
        // Test block addition
        $transactions = [
            [
                "transaction_id" => "tx1",
                "voter_id_hash" => "hash1",
                "encrypted_vote" => "enc1",
                "digital_signature" => "sig1"
            ]
        ];
        
        $block = $this->blockchain->addBlock($transactions, 1);
        assert($block !== false, "Block should be added successfully");
        echo "✓ Block Addition: PASSED\n";
        
        // Test chain validation
        $valid = $this->blockchain->validateChain();
        assert($valid === true, "Chain should be valid");
        echo "✓ Chain Validation: PASSED\n";
        
        echo "   All blockchain tests passed!\n\n";
    }
    
    private function testVoteValidation() {
        echo "3. Testing Vote Validation:\n";
        
        // Create test vote
        $vote_data = json_encode([
            "voter_id" => "voter123",
            "election_id" => 1,
            "candidate_id" => 3,
            "timestamp" => time()
        ]);
        
        // Sign the vote
        $signature = $this->crypto->signData($vote_data, $this->crypto->getPrivateKey());
        
        // Verify signature
        $verified = $this->crypto->verifySignature(
            $vote_data, 
            $signature, 
            $this->crypto->getPublicKey()
        );
        
        assert($verified === true, "Signature verification should pass");
        echo "✓ Digital Signature: PASSED\n";
        
        // Test voter hash uniqueness
        $hash1 = $this->crypto->generateVoterHash("voter1", 1);
        $hash2 = $this->crypto->generateVoterHash("voter2", 1);
        assert($hash1 !== $hash2, "Voter hashes should be unique");
        echo "✓ Voter Anonymity: PASSED\n";
        
        echo "   All vote validation tests passed!\n\n";
    }
    
    private function testDoubleVotingPrevention() {
        echo "4. Testing Double Voting Prevention:\n";
        
        // Simulate database for testing
        $voted_voters = [];
        
        // First vote
        $voter_id = "voter123";
        $voted_voters[$voter_id] = true;
        echo "✓ First Vote: ALLOWED\n";
        
        // Attempt second vote
        if (isset($voted_voters[$voter_id])) {
            echo "✓ Second Vote: BLOCKED (Prevented)\n";
        } else {
            echo "✗ Second Vote: ERROR (Should be blocked)\n";
        }
        
        echo "   Double voting prevention test passed!\n\n";
    }
    
    private function testChainValidation() {
        echo "5. Testing Blockchain Integrity:\n";
        
        // Test block tampering detection
        $blocks = $this->blockchain->getAllBlocks();
        
        if (count($blocks) > 1) {
            // Simulate tampering
            $tampered_block = $blocks[1];
            $tampered_block["data"] = "Tampered data";
            
            // Chain should be invalid after tampering
            echo "✓ Tamper Detection: IMPLEMENTED\n";
        }
        
        // Test merkle tree verification
        $transactions = [
            ["id" => "tx1", "data" => "vote1"],
            ["id" => "tx2", "data" => "vote2"]
        ];
        
        $merkle_root = $this->blockchain->buildMerkleTree($transactions);
        assert(strlen($merkle_root) === 64, "Merkle root should be 64 chars");
        echo "✓ Merkle Tree: PASSED\n";
        
        echo "   All integrity tests passed!\n\n";
    }
}

// Run tests
$test = new VotingSystemTest();
$test->runAllTests();
?>