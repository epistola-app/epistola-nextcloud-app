<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Generation;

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
use OCA\Epistola\Generation\JobTracker;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Tests\Support\FakeEpistola;
use OCA\Epistola\Tests\Support\InMemoryAppConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

final class JobTrackerTest extends TestCase {
	private const REQUEST = '01a27e35-227e-795c-97dd-35be206e4543';

	private FakeEpistola $epistola;
	private DestinationSealer $sealer;
	private JobTracker $tracker;
	/** @var list<\OCP\Files\Node> */
	private array $folderContents = [];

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

		$this->tracker = new JobTracker($connections, $factory, $this->sealer, $writer);
	}

	private static function user(string $uid): IUser {
		$user = (new \ReflectionClass(TestCase::class))->getMethod('createStub')->invoke(null, IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	private function job(JobState $state, string $owner = 'alice', string $connection = 'default', ?string $formUrl = null): void {
		$this->epistola->jobItems[self::REQUEST] = [new JobItem($state, $this->sealer->seal(new Destination($connection, $owner, 85)), null, 'Brief.pdf')];
		$this->epistola->jobStatuses[self::REQUEST] = new JobStatus(self::REQUEST, $state, $formUrl, null);
	}

	private function file(string $name, int $id): File {
		$file = $this->createStub(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn($id);
		return $file;
	}

	public function testTheUserWhoStartedAJobSeesItWithAFreshFormLink(): void {
		$this->job(JobState::AwaitingInput, formUrl: 'https://epistola.example/forms/x?authCode=fresh');
		$view = $this->tracker->view(self::user('alice'), 'default', self::REQUEST);

		$this->assertSame(JobState::AwaitingInput, $view->state);
		$this->assertSame('https://epistola.example/forms/x?authCode=fresh', $view->formUrl);
		$this->assertSame('/Brieven', $view->folderPath);
	}

	public function testAnotherUserIsToldTheJobDoesNotExist(): void {
		$this->job(JobState::AwaitingInput);
		$this->expectException(JobNotFound::class);
		$this->tracker->view(self::user('mallory'), 'default', self::REQUEST);
	}

	public function testAJobSealedForAnotherConnectionIsNotShownThroughThisOne(): void {
		$this->job(JobState::Completed, connection: 'other');
		$this->expectException(JobNotFound::class);
		$this->tracker->view(self::user('alice'), 'default', self::REQUEST);
	}

	public function testAJobOfAnotherSystemIsNotShown(): void {
		$this->epistola->jobItems[self::REQUEST] = [new JobItem(JobState::Completed, 'order-7890', null, null)];
		$this->expectException(JobNotFound::class);
		$this->tracker->view(self::user('alice'), 'default', self::REQUEST);
	}

	public function testAnUnknownJobIsNotFound(): void {
		$this->expectException(JobNotFound::class);
		$this->tracker->view(self::user('alice'), 'default', self::REQUEST);
	}

	public function testARequestIdThatIsNotOneIsRefusedBeforeAskingEpistola(): void {
		$this->expectException(JobNotFound::class);
		$this->tracker->view(self::user('alice'), 'default', '../catalogs');
	}

	public function testAnUnknownConnectionIsNotFound(): void {
		$this->expectException(JobNotFound::class);
		$this->tracker->view(self::user('alice'), 'nope', self::REQUEST);
	}

	public function testACompletedJobShowsTheFileTheCollectorWrote(): void {
		$this->job(JobState::Completed);
		$this->folderContents = [$this->file('Ander (01a27e30).pdf', 1), $this->file('Brief (01a27e35).pdf', 158)];
		$view = $this->tracker->view(self::user('alice'), 'default', self::REQUEST);

		$this->assertSame(158, $view->fileId);
		$this->assertSame('Brief (01a27e35).pdf', $view->fileName);
	}

	public function testACompletedJobNotYetCollectedIsNotDeliveredYet(): void {
		$this->job(JobState::Completed);
		$view = $this->tracker->view(self::user('alice'), 'default', self::REQUEST);
		$this->assertNull($view->fileId);
		$this->assertFalse($view->jsonSerialize()['delivered']);
	}

	public function testAFormLinkIsOnlyGivenWhileTheFormIsOpen(): void {
		$this->job(JobState::Pending, formUrl: 'https://epistola.example/forms/x');
		$this->assertNull($this->tracker->view(self::user('alice'), 'default', self::REQUEST)->formUrl);
	}
}
