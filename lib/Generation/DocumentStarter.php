<?php

declare(strict_types=1);

namespace OCA\Epistola\Generation;

use OCA\Epistola\Collector\DeliveryLease;
use OCA\Epistola\Connection\ConnectionRepository;
use OCA\Epistola\Context\ContactDirectory;
use OCA\Epistola\Context\NextcloudContextBuilder;
use OCA\Epistola\Destination\Destination;
use OCA\Epistola\Destination\DestinationSealer;
use OCA\Epistola\Epistola\ClientIdentity;
use OCA\Epistola\Epistola\EpistolaApiFactory;
use OCA\Epistola\Epistola\Model\GenerationRequest;
use OCA\Epistola\Epistola\Model\Interaction;
use OCA\Epistola\Epistola\Model\InteractionTrigger;
use OCA\Epistola\Storage\DocumentWriter;
use OCA\Epistola\Storage\FilenameBuilder;
use OCA\Epistola\Template\TemplateCatalogue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\L10N\IFactory;

/**
 * Starts a document: gathers what Nextcloud knows, seals where the result goes,
 * and submits it to Epistola. The job is not stored; the collector finishes the job
 * from what the result carries (ADR 0003, 0004).
 */
class DocumentStarter {
	public function __construct(
		private readonly ConnectionRepository $connections,
		private readonly TemplateCatalogue $catalogue,
		private readonly EpistolaApiFactory $apiFactory,
		private readonly ContactDirectory $contacts,
		private readonly NextcloudContextBuilder $contextBuilder,
		private readonly DestinationSealer $sealer,
		private readonly DocumentWriter $writer,
		private readonly IURLGenerator $urlGenerator,
		private readonly IFactory $l10nFactory,
		private readonly ITimeFactory $time,
		private readonly JobProofs $proofs,
		private readonly DeliveryLease $lease,
		private readonly ClientIdentity $identity,
	) {
	}

	public function start(IUser $user, #[\SensitiveParameter] StartDocument $command): StartedDocument {
		$choice = $this->catalogue->resolve($user, $command->connectionId, $command->catalog, $command->templateKey);
		$connection = $this->connections->get($choice->connectionId);

		$folder = $this->writer->chosenFolder($user, $command->folderId);
		if ($folder === null) {
			throw new InvalidDestination('The folder does not exist, or you cannot create files in it.');
		}
		if ($this->writer->isFull($folder)) {
			// Before anyone fills in a form for a document that cannot be saved.
			throw new NoRoom('There is not enough storage left in the folder.');
		}

		$recipient = $command->recipientId !== null ? $this->contacts->find($command->recipientId) : null;
		$api = $this->apiFactory->forConnection($connection);
		$contract = $api->dataContract($choice->catalog, $choice->release, $choice->templateKey);
		$data = $command->data + $this->contextBuilder->build($user, $connection, $recipient, $folder->getName(), $contract);

		$returnUrl = $this->urlGenerator->linkToRouteAbsolute('epistola.page.returned', ['connectionId' => $connection->id]);
		$filename = FilenameBuilder::forRequest($choice->templateName, $recipient?->name, $this->time->getDateTime());
		$submission = $api->generate(new GenerationRequest(
			catalog: $choice->catalog,
			templateKey: $choice->templateKey,
			environment: $choice->environment,
			data: $data,
			filename: $filename,
			correlationId: $this->sealer->seal(new Destination($connection->id, $user->getUID(), $folder->getId())),
			interaction: $command->mode === GenerationMode::Interactive
				? new Interaction(InteractionTrigger::Always, $returnUrl, $choice->templateName, self::locale($this->l10nFactory->getUserLanguage($user)))
				: null,
			routingKey: $this->lease->partitions($connection->id, $this->identity->nodeId())?->routingKey(),
		));

		$nextUrl = match (true) {
			$command->mode !== GenerationMode::Interactive => null,
			// Our page for the form, which finds out whether Epistola allows that (ADR 0007).
			$submission->formUrl !== null && $connection->formInNextcloud => $this->urlGenerator->linkToRouteAbsolute('epistola.page.form', ['connectionId' => $connection->id, 'requestId' => $submission->requestId]),
			$submission->formUrl !== null => $submission->formUrl,
			default => $returnUrl . '?' . http_build_query(['epistolaRequestId' => $submission->requestId, 'epistolaRequestStatus' => $submission->state->value]),
		};
		$proof = new JobProof($connection->id, $submission->requestId, $folder->getId(), FilenameBuilder::forResult($filename, $submission->requestId, $choice->templateKey));
		return new StartedDocument($connection->id, $submission->requestId, $nextUrl, $this->proofs->issue($user, $proof));
	}

	/** Nextcloud's `de_DE` as the BCP 47 tag the contract asks for, `de-DE`. */
	private static function locale(string $language): ?string {
		$tag = str_replace('_', '-', $language);
		return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $tag) === 1 ? $tag : null;
	}
}
