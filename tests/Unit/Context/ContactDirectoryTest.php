<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Context;

use OCA\Epistola\Context\ContactDirectory;
use OCP\Contacts\IManager;
use OCP\Share\IManager as ShareManager;
use PHPUnit\Framework\TestCase;

final class ContactDirectoryTest extends TestCase {
	/** A contact as Nextcloud's contacts manager returns it (AddressBookImpl::vCard2Array). */
	private const CONTACT = [
		'URI' => 'bob.vcf',
		'UID' => 'b0b-uid',
		'FN' => 'Bob de Vries',
		'ORG' => 'Gemeente Voorbeeld;Burgerzaken',
		'EMAIL' => ['bob@example.org', 'b.devries@example.org'],
		'TEL' => ['+31 6 12345678'],
		'ADR' => [';2e verdieping;Dorpsstraat 1;Utrecht;Utrecht;1234 AB;Nederland'],
		'addressbook-key' => '7',
	];

	public function testAVCardAddressBecomesThePostalAddressFields(): void {
		$address = ContactDirectory::address(self::CONTACT);
		$this->assertSame('Bob de Vries', $address->name);
		$this->assertSame('Dorpsstraat 1 2e verdieping', $address->address);
		$this->assertSame('1234 AB', $address->postalCode);
		$this->assertSame('Utrecht', $address->city);
		$this->assertSame('Nederland', $address->country);
		$this->assertSame('bob@example.org', $address->email);
		$this->assertSame('Gemeente Voorbeeld', $address->organisation);
	}

	public function testAContactWithoutAnAddressLeavesTheAddressFieldsOut(): void {
		$address = ContactDirectory::address(['UID' => 'x', 'FN' => 'Alice']);
		$this->assertSame(['name' => 'Alice'], $address->toArray());
	}

	public function testAContactIsFoundAgainByTheIdTheSearchGaveIt(): void {
		$contacts = $this->createStub(IManager::class);
		$contacts->method('isEnabled')->willReturn(true);
		$contacts->method('search')->willReturnCallback(static fn (string $pattern, array $properties) => match ($properties) {
			['UID'] => $pattern === 'b0b-uid' ? [self::CONTACT] : [],
			default => [self::CONTACT],
		});
		$directory = new ContactDirectory($contacts, $this->sharing(true));

		$summary = $directory->search('bob')[0];
		$this->assertSame('Bob de Vries', $directory->find($summary->id)?->name);
	}

	public function testAContactFromAnotherAddressBookWithTheSameUidIsNotTaken(): void {
		$contacts = $this->createStub(IManager::class);
		$contacts->method('isEnabled')->willReturn(true);
		$contacts->method('search')->willReturn([self::CONTACT]);
		$this->assertNull((new ContactDirectory($contacts, $this->sharing(true)))->find('8:b0b-uid'));
	}

	private function sharing(bool $fullMatch): ShareManager {
		$sharing = $this->createStub(ShareManager::class);
		$sharing->method('allowEnumerationFullMatch')->willReturn($fullMatch);
		return $sharing;
	}

	public function testBothLookupsFollowTheServersRulesOnFindingColleagues(): void {
		foreach ([true, false] as $fullMatch) {
			$asked = [];
			$contacts = $this->createStub(IManager::class);
			$contacts->method('isEnabled')->willReturn(true);
			$contacts->method('search')->willReturnCallback(static function (string $pattern, array $properties, array $options) use (&$asked): array {
				$asked[] = [$options['enumeration'] ?? null, $options['fullmatch'] ?? null];
				return [];
			});
			$directory = new ContactDirectory($contacts, $this->sharing($fullMatch));
			$directory->search('bob');
			$directory->find('1:bob');
			$this->assertSame([[false, $fullMatch], [false, $fullMatch]], $asked);
		}
	}
}
