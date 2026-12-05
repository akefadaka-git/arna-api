<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services\Simulation;

use LogicException;
use RuntimeException;

/**
 * Process-isolated online-voting protocol simulator.
 *
 * This class is intentionally unavailable outside Laravel's testing
 * environment. It is a protocol harness, not a production voting service:
 * a controller/route adapter exists only while APP_ENV=testing; there is no production route, durable ballot store, or production feature flag.
 */
final class GovernanceElectionOnlineVotingSimulation
{
    private const SESSION_KEY = 'arna.synthetic_online_vote.elections';

    private array $elections = [];

    public function __construct()
    {
        if (!app()->environment('testing')) {
            throw new LogicException('Online voting simulation is available only in the testing environment.');
        }

        // The HTTP test adapter may span multiple PHP requests. Persist only
        // its fabricated protocol state in the isolated test session.
        if (app()->bound('session.store')) {
            $stored = session()->get(self::SESSION_KEY, []);
            if (is_array($stored)) {
                $this->elections = $stored;
            }
        }
    }

    public function createSyntheticElection(
        int $tenantId,
        int $electionId,
        array $syntheticVoters,
        array $candidateIds
    ): void {
        $key = $this->key($tenantId, $electionId);
        if (isset($this->elections[$key])) {
            throw new RuntimeException('Synthetic election already exists.');
        }
        if ($tenantId < 1 || $electionId < 1 || $syntheticVoters === [] || $candidateIds === []) {
            throw new RuntimeException('Synthetic election requires tenant, election, voters and candidates.');
        }
        if (count(array_unique($syntheticVoters)) !== count($syntheticVoters)) {
            throw new RuntimeException('Synthetic voter references must be unique.');
        }
        foreach ($syntheticVoters as $voter) {
            if (!is_string($voter) || !preg_match('/^SYNTH-[A-Z0-9-]{3,48}$/', $voter)) {
                throw new RuntimeException('Only synthetic voter references are accepted.');
            }
        }
        $originalCandidateCount = count($candidateIds);
        $candidateIds = array_values(array_unique(array_map('intval', $candidateIds)));
        if (in_array(0, $candidateIds, true) || count($candidateIds) !== $originalCandidateCount || min($candidateIds) < 1) {
            throw new RuntimeException('Candidate identifiers must be unique positive integers.');
        }

        $this->elections[$key] = [
            'status' => 'open',
            'eligible' => array_fill_keys($syntheticVoters, true),
            'issued' => [],
            'credentialed_voters' => [],
            'voted_voters' => [],
            'used' => [],
            'candidate_ids' => array_fill_keys($candidateIds, true),
            'ballots' => [],
            'idempotency' => [],
            'events' => [['type' => 'synthetic_election_opened', 'at' => now()->toISOString()]],
            'encryption_key' => random_bytes(32),
        ];
        $this->persist();
    }

    public function issueCredential(int $tenantId, int $electionId, string $syntheticVoterRef): string
    {
        $election = &$this->election($tenantId, $electionId);
        if ($election['status'] !== 'open' || !isset($election['eligible'][$syntheticVoterRef]) || isset($election['credentialed_voters'][$syntheticVoterRef])) {
            throw new RuntimeException('Synthetic voter is not eligible for this open election.');
        }
        $credential = bin2hex(random_bytes(32));
        $digest = hash('sha256', $credential);
        if (isset($election['issued'][$digest])) {
            throw new RuntimeException('Credential collision; retry issuance.');
        }
        $election['issued'][$digest] = $syntheticVoterRef;
        $election['credentialed_voters'][$syntheticVoterRef] = true;
        $election['events'][] = ['type' => 'synthetic_credential_issued', 'at' => now()->toISOString()];
        $this->persist();
        return $credential;
    }

    public function cast(
        int $tenantId,
        int $electionId,
        string $credential,
        int $candidateId,
        string $idempotencyKey
    ): string {
        $election = &$this->election($tenantId, $electionId);
        if ($election['status'] !== 'open') {
            throw new RuntimeException('Election is not open for voting.');
        }
        if (!isset($election['candidate_ids'][$candidateId])) {
            throw new RuntimeException('Candidate is not on this synthetic election ballot.');
        }
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new RuntimeException('A valid idempotency key is required.');
        }
        $digest = hash('sha256', $credential);
        if (isset($election['idempotency'][$idempotencyKey])) {
            $prior = $election['idempotency'][$idempotencyKey];
            if (hash_equals($prior['credential_digest'], $digest) && $prior['candidate_id'] === $candidateId) {
                return $prior['receipt'];
            }
            throw new RuntimeException('Idempotency key has already been used by another credential.');
        }
        $voterRef = $election['issued'][$digest] ?? null;
        if ($voterRef === null || isset($election['used'][$digest]) || isset($election['voted_voters'][$voterRef])) {
            throw new RuntimeException('Credential is invalid or has already been used.');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            (string) $candidateId,
            'aes-256-gcm',
            $election['encryption_key'],
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );
        if ($ciphertext === false) {
            throw new RuntimeException('Synthetic ballot encryption failed.');
        }

        // The ballot row contains no voter reference or credential digest.
        $receipt = bin2hex(random_bytes(16));
        $election['ballots'][] = ['receipt' => $receipt, 'nonce' => $nonce, 'tag' => $tag, 'ciphertext' => $ciphertext];
        $election['used'][$digest] = true;
        $election['voted_voters'][$voterRef] = true;
        unset($election['issued'][$digest]);
        $election['idempotency'][$idempotencyKey] = ['receipt' => $receipt, 'credential_digest' => $digest, 'candidate_id' => $candidateId];
        $election['events'][] = ['type' => 'synthetic_ballot_cast', 'at' => now()->toISOString()];
        $this->persist();
        return $receipt;
    }

    public function close(int $tenantId, int $electionId): void
    {
        $election = &$this->election($tenantId, $electionId);
        if ($election['status'] !== 'open') {
            throw new RuntimeException('Synthetic election is not open.');
        }
        $election['status'] = 'closed';
        $election['events'][] = ['type' => 'synthetic_election_closed', 'at' => now()->toISOString()];
        $this->persist();
    }

    public function tally(int $tenantId, int $electionId): array
    {
        $election = &$this->election($tenantId, $electionId);
        if ($election['status'] !== 'closed') {
            throw new RuntimeException('Tally is unavailable until the synthetic election is closed.');
        }
        $tally = array_fill_keys(array_keys($election['candidate_ids']), 0);
        foreach ($election['ballots'] as $ballot) {
            $candidate = openssl_decrypt(
                $ballot['ciphertext'],
                'aes-256-gcm',
                $election['encryption_key'],
                OPENSSL_RAW_DATA,
                $ballot['nonce'],
                $ballot['tag']
            );
            if ($candidate === false || !array_key_exists((int) $candidate, $tally)) {
                throw new RuntimeException('Synthetic ballot integrity verification failed.');
            }
            $tally[(int) $candidate]++;
        }
        ksort($tally);
        $election['events'][] = ['type' => 'synthetic_tally_completed', 'at' => now()->toISOString()];
        $this->persist();
        return ['ballot_count' => count($election['ballots']), 'votes' => $tally];
    }

    public function auditEvents(int $tenantId, int $electionId): array
    {
        return $this->election($tenantId, $electionId)['events'];
    }

    public function ballotStorageShape(int $tenantId, int $electionId): array
    {
        return array_map(static fn (array $ballot): array => array_keys($ballot), $this->election($tenantId, $electionId)['ballots']);
    }

    private function &election(int $tenantId, int $electionId): array
    {
        $key = $this->key($tenantId, $electionId);
        if (!isset($this->elections[$key])) {
            throw new RuntimeException('Synthetic election was not found in this tenant.');
        }
        return $this->elections[$key];
    }

    private function persist(): void
    {
        if (app()->bound('session.store')) {
            session()->put(self::SESSION_KEY, $this->elections);
        }
    }

    private function key(int $tenantId, int $electionId): string
    {
        return $tenantId . ':' . $electionId;
    }
}
