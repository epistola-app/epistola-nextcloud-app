<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Generation;

use OCA\Epistola\Generation\JobProof;
use OCA\Epistola\Generation\JobProofs;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

final class JobProofsTest extends TestCase {
	private int $now = 1_000_000;
	private JobProofs $proofs;
	private ICrypto $crypto;

	protected function setUp(): void {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->crypto = $this->createStub(ICrypto::class);
		$this->crypto->method('encrypt')->willReturnCallback(static fn (string $plain): string => 'sealed:' . base64_encode($plain));
		$this->crypto->method('decrypt')->willReturnCallback(static fn (string $sealed): string => str_starts_with($sealed, 'sealed:') ? (string)base64_decode(substr($sealed, 7), true) : throw new \Exception('HMAC does not match.'));
		$this->proofs = new JobProofs($this->crypto, $time);
	}

	private function user(string $uid): IUser {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testAProofComesBackAsItWasIssued(): void {
		foreach (['Brief (01a27e35).pdf', null] as $name) {
			$proof = new JobProof('default', '01a27e35-227e-795c-97dd-35be206e4543', 85, $name);
			$this->assertEquals($proof, $this->proofs->read($this->user('alice'), $this->proofs->issue($this->user('alice'), $proof)));
		}
	}

	public function testAProofIsWorthNothingToSomeoneElseOrAfterADay(): void {
		$sealed = $this->proofs->issue($this->user('alice'), new JobProof('default', 'x', 85, null));
		$this->assertNull($this->proofs->read($this->user('mallory'), $sealed));
		$this->now += 24 * 3600 + 1;
		$this->assertNull($this->proofs->read($this->user('alice'), $sealed));
	}

	public function testWhatThisNextcloudDidNotIssueAsAProofIsRefused(): void {
		$alice = $this->user('alice');
		$this->assertNull($this->proofs->read($alice, 'made up'));
		// Encrypted with the same secret, but for another purpose.
		$this->assertNull($this->proofs->read($alice, $this->crypto->encrypt('a password')));
		$this->assertNull($this->proofs->read($alice, $this->crypto->encrypt('["other","alice",9999999999,"default","x",85,null]')));
	}
}
