<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Collector;

use OCA\Epistola\Collector\Outcome;
use OCA\Epistola\Collector\ResultHandler;
use OCA\Epistola\Collector\TransientFailure;
use OCA\Epistola\Connection\Connection;
use OCA\Epistola\Connection\OrganisationDetails;
use OCA\Epistola\Destination\Destination;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Destination\SealingKeys;
use OCA\Epistola\Epistola\EpistolaException;
use OCA\Epistola\Epistola\EpistolaUnavailable;
use OCA\Epistola\Epistola\Model\JobState;
use OCA\Epistola\Notification\NotificationSender;
use OCA\Epistola\Storage\ActingUser;
use OCA\Epistola\Storage\DocumentTagger;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Tests\Support\FakeDatabase;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCA\Epistola\Tests\Support\RecordingLogger;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotEnoughSpaceException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

final class ResultHandlerTest extends TestCase {
	private DestinationSealer $sealer;
	private FakeEpistola $epistola;
	private Connection $connection;
	private RecordingLogger $logger;
	/** @var array<string, string> name => content written */
	private array $written = [];
	/** @var list<string> */
	private array $existing = [];
	private bool $existingIsTagged = true;
	private int $completed = 0;
	private ?string $announced = null;
	/** @var list<string> */
	private array $notified = [];
	/** @var list<string> */
	private array $tagged = [];
	/** @var list<string> */
	private array $actedAs = [];
	private ?\Exception $writeFailure = null;
	private ?\Exception $notificationFailure = null;
	private ?IUser $user;

	protected function setUp(): void {
		[$config] = InMemoryAppConfig::create($this);
		$random = $this->createStub(ISecureRandom::class);
		$random->method('generate')->willReturn('k123456');
		$keys = new SealingKeys($config, $random);
		$keys->ensureActive();
		$this->sealer = new DestinationSealer($keys);
		$this->epistola = new FakeEpistola();
		$this->connection = self::connection('default', true);
		$this->logger = new RecordingLogger();
		$this->user = $this->createStub(IUser::class);
		$this->user->method('getUID')->willReturn('alice.van.dijk');
	}

	private static function connection(string $id, bool $deleteAfterDownload): Connection {
		return new Connection($id, 'Demo', 'https://epistola.example/api', 'demo', 'epk', null, new OrganisationDetails(), $deleteAfterDownload);
	}

	private function handler(): ResultHandler {
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'alice.van.dijk' ? $this->user : null);

		$folder = $this->createStub(Folder::class);
		$writer = $this->createStub(DocumentWriter::class);
		$writer->method('targetFolder')->willReturn($folder);
		$writer->method('displayPath')->willReturn('/Brieven');
		$writer->method('find')->willReturnCallback(fn (Folder $f, string $name): ?File => in_array($name, $this->existing, true) ? $this->createStub(File::class) : null);
		$writer->method('complete')->willReturnCallback(function (File $file): File {
			$this->completed++;
			return $file;
		});
		$writer->method('write')->willReturnCallback(function (Folder $f, string $name, $content): File {
			if ($this->writeFailure !== null) {
				throw $this->writeFailure;
			}
			$this->written[$name] = stream_get_contents($content);
			$file = $this->createStub(File::class);
			$file->method('getName')->willReturn($name);
			return $file;
		});

		$tagger = $this->createStub(DocumentTagger::class);
		$tagger->method('isTagged')->willReturnCallback(fn (): bool => $this->existingIsTagged);
		$tagger->method('tag')->willReturnCallback(function (File $f, string $catalogKey, string $templateKey): void {
			$this->tagged[] = "$catalogKey/$templateKey";
		});

		$notifications = $this->createStub(NotificationSender::class);
		$notifications->method('outcomeOf')->willReturnCallback(fn (): ?string => $this->announced);
		foreach (['documentReady', 'documentFailed', 'documentDidNotFit', 'formExpired'] as $method) {
			$notifications->method($method)->willReturnCallback(function () use ($method): void {
				if ($this->notificationFailure !== null) {
					throw $this->notificationFailure;
				}
				$this->notified[] = $method;
			});
		}
		$acting = $this->createStub(ActingUser::class);
		$acting->method('run')->willReturnCallback(function (IUser $user, \Closure $do): mixed {
			$this->actedAs[] = $user->getUID();
			return $do();
		});
		return new ResultHandler($this->sealer, $users, $writer, $tagger, $notifications, $acting, new FakeDatabase(), $this->logger);
	}

	private function sealedFor(string $connectionId = 'default', string $user = 'alice.van.dijk'): string {
		return $this->sealer->seal(new Destination($connectionId, $user, 42));
	}

	public function testACompletedDocumentIsWrittenTaggedAndAnnounced(): void {
		$this->epistola->documents['document-5'] = '%PDF-1.7 the letter';
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));

		$this->assertSame(Outcome::Delivered, $outcome);
		$this->assertSame(['Brief - Bob - 2026-12-16 (000000000005).pdf' => '%PDF-1.7 the letter'], $this->written);
		$this->assertSame(['epistola-demo/simple-letter'], $this->tagged);
		$this->assertSame(['documentReady'], $this->notified);
		$this->assertSame(['alice.van.dijk'], $this->actedAs, 'in the files of its owner, as its owner');
	}

	public function testAResultDeliveredTwiceIsWrittenOnce(): void {
		$this->existing[] = 'Brief - Bob - 2026-12-16 (000000000005).pdf';
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));

		$this->assertSame(Outcome::AlreadyDelivered, $outcome);
		$this->assertSame([], $this->epistola->downloaded);
		$this->assertSame([], $this->notified);
	}

	public function testAResultFromAnotherSystemIsNotOurs(): void {
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, 'order-7890'));
		$this->assertSame(Outcome::NotOurs, $outcome);
		$this->assertSame([], $this->epistola->downloaded);
	}

	public function testAResultSealedForAnotherConnectionIsNotDeliveredFromThisOne(): void {
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor('gemeente-b')));
		$this->assertSame(Outcome::NotOurs, $outcome);
		$this->assertSame([], $this->epistola->downloaded);
	}

	public function testADocumentForADeletedUserIsSkippedWithoutDownloading(): void {
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor(user: 'gone')));
		$this->assertSame(Outcome::Skipped, $outcome);
		$this->assertSame([], $this->epistola->downloaded);
	}

	public function testAFailedGenerationIsReportedToItsUser(): void {
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor(), JobState::Failed));
		$this->assertSame(Outcome::Reported, $outcome);
		$this->assertSame(['documentFailed'], $this->notified);
	}

	public function testAnExpiredFormIsReportedToItsUser(): void {
		$this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor(), JobState::Cancelled, 'expired'));
		$this->assertSame(['formExpired'], $this->notified);
	}

	public function testAFormTheUserCancelledIsNotReportedBackToThem(): void {
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor(), JobState::Cancelled, 'cancelled'));
		$this->assertSame(Outcome::Skipped, $outcome);
		$this->assertSame([], $this->notified);
	}

	public function testAStorageFailureIsRetriedLater(): void {
		$this->writeFailure = new \OCP\Files\NotPermittedException('locked');
		$this->expectException(TransientFailure::class);
		$this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));
	}

	public function testAFullQuotaIsReportedRatherThanRetried(): void {
		$this->writeFailure = new NotEnoughSpaceException();
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));
		$this->assertSame(Outcome::Reported, $outcome);
		$this->assertSame(['documentDidNotFit'], $this->notified);
		$this->assertSame([], $this->epistola->deleted, 'the document stays in Epistola');
	}

	public function testADownloadEpistolaRefusesForGoodIsReported(): void {
		$failing = $this->createStub(\OCA\Epistola\Epistola\EpistolaApi::class);
		$failing->method('download')->willThrowException(new EpistolaException(404, null, 'Not Found', null));
		$outcome = $this->handler()->handle($this->connection, $failing, FakeEpistola::result(5, $this->sealedFor()));
		$this->assertSame(Outcome::Reported, $outcome);
	}

	public function testADownloadThatFailsForNowIsRetriedLater(): void {
		$failing = $this->createStub(\OCA\Epistola\Epistola\EpistolaApi::class);
		$failing->method('download')->willThrowException(new EpistolaException(503, null, 'Unavailable', null));
		$this->expectException(TransientFailure::class);
		$this->handler()->handle($this->connection, $failing, FakeEpistola::result(5, $this->sealedFor()));
	}

	public function testNothingLoggedNamesTheUser(): void {
		$handler = $this->handler();
		$handler->handle($this->connection, $this->epistola, FakeEpistola::result(1, $this->sealedFor(), JobState::Failed));
		$handler->handle($this->connection, $this->epistola, FakeEpistola::result(2, $this->sealedFor(user: 'gone')));
		$handler->giveUp($this->connection, FakeEpistola::result(3, $this->sealedFor()));

		$this->assertNotSame([], $this->logger->records);
		$this->assertStringNotContainsString('alice', $this->logger->text());
		$this->assertStringNotContainsString('gone', $this->logger->text());
	}

	public function testANotificationThatFailsUndoesNothing(): void {
		$this->notificationFailure = new \RuntimeException('notifications are down');
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));
		$this->assertSame(Outcome::Delivered, $outcome);

		$this->assertSame(Outcome::Reported, $this->handler()->giveUp($this->connection, FakeEpistola::result(6, $this->sealedFor())));
	}

	public function testACopyThatIsGoneAlreadyDoesNotStopTheOtherDeletions(): void {
		$tried = [];
		$api = $this->createStub(\OCA\Epistola\Epistola\EpistolaApi::class);
		$api->method('delete')->willReturnCallback(static function (string $id) use (&$tried): void {
			$tried[] = $id;
			match ($id) {
				'gone' => throw new EpistolaException(404, null, 'Not Found', null),
				'refused' => throw new EpistolaException(403, null, 'Forbidden', null),
				'down' => throw new EpistolaUnavailable('Connection refused'),
				default => null,
			};
		});
		$this->handler()->deleteDelivered($api, ['gone', 'refused', 'a', 'down', 'b']);

		$this->assertSame(['gone', 'refused', 'a', 'down'], $tried, 'an Epistola that is down is not asked again for each');
		$this->assertCount(2, $this->logger->records);
	}

	public function testADeliveryThatWasInterruptedIsFinished(): void {
		// The file is there, but not the tag, which comes last.
		$this->existing[] = 'Brief - Bob - 2026-12-16 (000000000005).pdf';
		$this->existingIsTagged = false;
		$outcome = $this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));

		$this->assertSame(Outcome::Delivered, $outcome);
		$this->assertSame(1, $this->completed);
		$this->assertSame([], $this->written, 'no second file');
		$this->assertSame(['documentReady'], $this->notified);
		$this->assertCount(1, $this->tagged);
	}

	public function testAnInterruptedDeliveryThatWasAnnouncedIsNotAnnouncedAgain(): void {
		$this->existing[] = 'Brief - Bob - 2026-12-16 (000000000005).pdf';
		$this->existingIsTagged = false;
		$this->announced = NotificationSender::DOCUMENT_READY;
		$this->handler()->handle($this->connection, $this->epistola, FakeEpistola::result(5, $this->sealedFor()));
		$this->assertSame([], $this->notified);
		$this->assertCount(1, $this->tagged);
	}
}
