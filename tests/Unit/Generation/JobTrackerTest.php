<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Generation;

use OCA\Epistola\Collector\CollectorReport;
use OCA\Epistola\Collector\ResultCollector;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Destination\Destination;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Destination\SealingKeys;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\JobItem;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Epistola\Model\JobStatus;
use OCA\Epistola\Generation\JobNotFound;
use OCA\Epistola\Generation\JobProof;
use OCA\Epistola\Generation\JobProofs;
use OCA\Epistola\Generation\JobTracker;
use OCA\Epistola\Generation\ProofRefused;
use OCA\Epistola\Notification\NotificationSender;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class JobTrackerTest extends TestCase {
	private const REQUEST = '01a27e35-227e-795c-97dd-35be206e4543';

	private FakeEpistola $epistola;
	private DestinationSealer $sealer;
	private JobTracker $tracker;
	/** @var list<\OCP\Files\Node> */
	private array $folderContents = [];
	/** @var array<string, string> user/request => what the user was told */
	private array $outcomes = [];
	/** @var list<string> */
	private array $turns = [];
	private \Closure $onTurn;

	protected function setUp(): void {
		[$config] = InMemoryAppConfig::create($this);
		$random = $this->createStub(ISecureRandom::class);
		$random->method('generate')->willReturn('k123456');
		$keys = new SealingKeys($config, $random);
		$keys->ensureActive();
		$this->sealer = new DestinationSealer($keys);

		$connections = new ConnectionRepository($config);
		$connections->save(new Connection('default', 'Demo', 'https://epistola.example/api', 'demo', 'epk', null, new OrganisationDetails()));
		$connections->save(new Connection('other', 'Other', 'https://other.example/api', 'other', 'epk', null, new OrganisationDetails()));

		$this->epistola = new FakeEpistola();
		$factory = $this->createStub(EpistolaApiFactory::class);
		$factory->method('forConnection')->willReturn($this->epistola);

		$folder = $this->createStub(Folder::class);
		$folder->method('getDirectoryListing')->willReturnCallback(fn (): array => $this->folderContents);
		$writer = $this->createStub(DocumentWriter::class);
		$writer->method('targetFolder')->willReturn($folder);
		$writer->method('displayPath')->willReturn('/Brieven');

		$writer->method('find')->willReturnCallback(function (Folder $f, string $name): ?File {
			foreach ($this->folderContents as $node) {
				if ($node->getName() === $name) {
					return $node;
				}
			}
			return null;
		});

		$proofs = $this->createStub(JobProofs::class);
		$proofs->method('issue')->willReturnCallback(static fn (IUser $user, JobProof $proof): string => serialize([$user->getUID(), $proof]));
		$proofs->method('read')->willReturnCallback(static function (IUser $user, string $sealed): ?JobProof {
			[$uid, $proof] = @unserialize($sealed) ?: [null, null];
			return $uid === $user->getUID() ? $proof : null;
		});
		$notifications = $this->createStub(NotificationSender::class);
		$notifications->method('outcomeOf')->willReturnCallback(fn (IUser $user, string $requestId): ?string => $this->outcomes[$user->getUID() . '/' . $requestId] ?? null);
		$collector = $this->createStub(ResultCollector::class);
		$collector->method('turn')->willReturnCallback(function (Connection $connection): CollectorReport {
			$this->turns[] = $connection->id;
			($this->onTurn)();
			return new CollectorReport();
		});
		$this->onTurn = static function (): void {
		};
		$this->tracker = new JobTracker($connections, $factory, $this->sealer, $writer, $proofs, $notifications, $collector, new NullLogger());
	}

	private static function user(string $uid): IUser {
		$user = (new \ReflectionClass(TestCase::class))->getMethod('createStub')->invoke(null, IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	private function job(JobState $state, string $owner = 'alice', string $connection = 'default', ?string $formUrl = null, ?string $cancelReason = null): void {
		$this->epistola->jobItems[self::REQUEST] = [new JobItem($state, $this->sealer->seal(new Destination($connection, $owner, 85)), null, 'Brief.pdf')];
		$this->epistola->jobStatuses[self::REQUEST] = new JobStatus(self::REQUEST, $state, $formUrl, $cancelReason);
	}

	private function file(string $name, int $id): File {
		$file = $this->createStub(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn($id);
		return $file;
	}

	public function testTheUserWhoStartedAJobSeesItWithAFreshFormLink(): void {
		$this->job(JobState::AwaitingInput, formUrl: 'https://epistola.example/forms/x?authCode=fresh');
		$view = $this->tracker->ask(self::user('alice'), 'default', self::REQUEST);

		$this->assertSame(JobState::AwaitingInput, $view->state);
		$this->assertSame('https://epistola.example/forms/x?authCode=fresh', $view->formUrl);
		$this->assertSame('/Brieven', $view->folderPath);
	}

	public function testAnotherUserIsToldTheJobDoesNotExist(): void {
		$this->job(JobState::AwaitingInput);
		$this->expectException(JobNotFound::class);
		$this->tracker->ask(self::user('mallory'), 'default', self::REQUEST);
	}

	public function testAJobSealedForAnotherConnectionIsNotShownThroughThisOne(): void {
		$this->job(JobState::Completed, connection: 'other');
		$this->expectException(JobNotFound::class);
		$this->tracker->ask(self::user('alice'), 'default', self::REQUEST);
	}

	public function testAJobOfAnotherSystemIsNotShown(): void {
		$this->epistola->jobItems[self::REQUEST] = [new JobItem(JobState::Completed, 'order-7890', null, null)];
		$this->expectException(JobNotFound::class);
		$this->tracker->ask(self::user('alice'), 'default', self::REQUEST);
	}

	public function testAnUnknownJobIsNotFound(): void {
		$this->expectException(JobNotFound::class);
		$this->tracker->ask(self::user('alice'), 'default', self::REQUEST);
	}

	public function testARequestIdThatIsNotOneIsRefusedBeforeAskingEpistola(): void {
		$this->expectException(JobNotFound::class);
		$this->tracker->ask(self::user('alice'), 'default', '../catalogs');
	}

	public function testAnUnknownConnectionIsNotFound(): void {
		$this->expectException(JobNotFound::class);
		$this->tracker->ask(self::user('alice'), 'nope', self::REQUEST);
	}

	public function testACompletedJobShowsTheFileTheCollectorWrote(): void {
		$this->job(JobState::Completed);
		$this->folderContents = [$this->file('Ander (35be206e4540).pdf', 1), $this->file('Brief (35be206e4543).pdf', 158)];
		$view = $this->tracker->ask(self::user('alice'), 'default', self::REQUEST);

		$this->assertSame(158, $view->fileId);
		$this->assertSame('Brief (35be206e4543).pdf', $view->fileName);
	}

	public function testACompletedJobNotYetCollectedIsNotDeliveredYet(): void {
		$this->job(JobState::Completed);
		$view = $this->tracker->ask(self::user('alice'), 'default', self::REQUEST);
		$this->assertNull($view->fileId);
		$this->assertFalse($view->jsonSerialize()['delivered']);
	}

	public function testAFormLinkIsOnlyGivenWhileTheFormIsOpen(): void {
		$this->job(JobState::Pending, formUrl: 'https://epistola.example/forms/x');
		$this->assertNull($this->tracker->ask(self::user('alice'), 'default', self::REQUEST)->formUrl);
	}

	public function testAnExpiredFormIsToldFromOneThatWasCancelled(): void {
		foreach (['expired' => 'expired', 'user' => null, 'caller' => null] as $reason => $problem) {
			$this->job(JobState::Cancelled, cancelReason: $reason);
			$this->assertSame($problem, $this->tracker->ask(self::user('alice'), 'default', self::REQUEST)->problem);
		}
	}

	private function proof(?string $fileName = 'Brief (35be206e4543).pdf', string $user = 'alice'): string {
		return serialize([$user, new JobProof('default', self::REQUEST, 85, $fileName)]);
	}

	public function testCheckingNeverAsksEpistolaAboutTheJob(): void {
		// The fake knows no such job, so any question about it would fail.
		$view = $this->tracker->check(self::user('alice'), $this->proof());

		$this->assertSame(JobState::Pending, $view->state);
		$this->assertSame('/Brieven', $view->folderPath);
		$this->assertSame(['default'], $this->turns);
	}

	public function testTheProofFromAskingIsGoodForChecking(): void {
		$this->job(JobState::Pending);
		$proof = $this->tracker->ask(self::user('alice'), 'default', self::REQUEST)->proof;
		$this->folderContents = [$this->file('Brief (35be206e4543).pdf', 158)];
		$this->assertSame(158, $this->tracker->check(self::user('alice'), (string)$proof)->fileId);
	}

	public function testADocumentThatIsThereNeedsNoTurn(): void {
		$this->folderContents = [$this->file('Brief (35be206e4543).pdf', 158)];
		$view = $this->tracker->check(self::user('alice'), $this->proof());

		$this->assertTrue($view->delivered);
		$this->assertSame(158, $view->fileId);
		$this->assertSame([], $this->turns);
	}

	public function testThePageThatDeliversSeesItsOwnDocumentAtOnce(): void {
		$this->onTurn = function (): void {
			$this->folderContents = [$this->file('Brief (35be206e4543).pdf', 158)];
		};
		$this->assertSame(158, $this->tracker->check(self::user('alice'), $this->proof())->fileId);
	}

	public function testAnOutcomeIsReadFromTheNotification(): void {
		foreach ([
			NotificationSender::DOCUMENT_FAILED => [JobState::Failed, null],
			NotificationSender::DOCUMENT_DID_NOT_FIT => [JobState::Failed, 'no-room'],
			NotificationSender::FORM_EXPIRED => [JobState::Cancelled, 'expired'],
		] as $outcome => $expected) {
			$this->outcomes['alice/' . self::REQUEST] = $outcome;
			$view = $this->tracker->check(self::user('alice'), $this->proof());
			$this->assertSame($expected, [$view->state, $view->problem]);
			$this->assertFalse($view->delivered);
		}
		$this->assertSame([], $this->turns);
	}

	public function testADocumentMovedSinceItArrivedStillCountsAsDelivered(): void {
		$this->outcomes['alice/' . self::REQUEST] = NotificationSender::DOCUMENT_READY;
		$view = $this->tracker->check(self::user('alice'), $this->proof());
		$this->assertTrue($view->delivered);
		$this->assertNull($view->fileId);
	}

	public function testADeliveryThatFailsForOthersIsNotThisPersonsError(): void {
		$this->onTurn = static function (): void {
			throw new \RuntimeException('database is locked');
		};
		$this->assertSame(JobState::Pending, $this->tracker->check(self::user('alice'), $this->proof())->state);
	}

	public function testSomeoneElsesProofIsRefused(): void {
		$this->expectException(ProofRefused::class);
		$this->tracker->check(self::user('mallory'), $this->proof());
	}
}
