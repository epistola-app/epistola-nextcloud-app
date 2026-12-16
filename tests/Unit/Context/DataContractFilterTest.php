<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Unit\Context;

use OCA\Epistola\Context\DataContractFilter;
use PHPUnit\Framework\TestCase;

final class DataContractFilterTest extends TestCase {
	private DataContractFilter $filter;

	protected function setUp(): void {
		$this->filter = new DataContractFilter();
	}

	/** @return array<string, mixed> a contract served by Epistola's demo catalog */
	private static function contract(string $template): array {
		return json_decode((string)file_get_contents(__DIR__ . "/../../fixtures/data-contracts/$template.json"), true, flags: JSON_THROW_ON_ERROR);
	}

	public function testAFieldTheTemplateDoesNotDeclareIsNotSent(): void {
		$kept = $this->filter->filter(['name' => 'Alice', 'recipient' => ['name' => 'Bob']], self::contract('hello-world'));
		$this->assertSame(['name' => 'Alice'], $kept);
	}

	public function testFieldsOfAReferencedDataTypeAreFollowedThroughDefs(): void {
		// simple-letter's recipient is the demo catalog's postal-address: name, address, city.
		$kept = $this->filter->filter([
			'recipient' => ['name' => 'Bob', 'address' => 'Dorpsstraat 1', 'city' => 'Utrecht', 'email' => 'bob@example.org', 'postalCode' => '1234 AB'],
		], self::contract('simple-letter'));
		$this->assertSame(['recipient' => ['name' => 'Bob', 'address' => 'Dorpsstraat 1', 'city' => 'Utrecht']], $kept);
	}

	public function testAValueOfTheWrongTypeIsDroppedSoTheFormAsksForIt(): void {
		$kept = $this->filter->filter(['recipient' => ['name' => 'Bob', 'address' => ['street' => 'Dorpsstraat 1']]], self::contract('simple-letter'));
		$this->assertSame(['recipient' => ['name' => 'Bob']], $kept);
	}

	public function testAValueOutsideAnEnumIsDropped(): void {
		$kept = $this->filter->filter(['decision' => 'maybe', 'caseReference' => 'Z-1'], self::contract('objection-decision'));
		$this->assertSame(['caseReference' => 'Z-1'], $kept);
	}

	public function testAClosedObjectKeepsOnlyItsDeclaredFields(): void {
		$kept = $this->filter->filter(['committee' => ['chair' => 'Mr. Chair', 'treasurer' => 'Someone']], self::contract('objection-decision'));
		$this->assertSame(['committee' => ['chair' => 'Mr. Chair']], $kept);
	}

	public function testListItemsOfTheWrongTypeAreDroppedAndTheRestKept(): void {
		$kept = $this->filter->filter(['attachments' => ['Bijlage 1', 7, 'Bijlage 2']], self::contract('simple-letter'));
		$this->assertSame(['attachments' => ['Bijlage 1', 'Bijlage 2']], $kept);
	}

	public function testADateIsKeptAsTheStringTheContractAsksFor(): void {
		$kept = $this->filter->filter(['date' => '2026-12-16'], self::contract('simple-letter'));
		$this->assertSame(['date' => '2026-12-16'], $kept);
	}

	public function testAnObjectThatDeclaresNoFieldsKeepsWhateverItIsGiven(): void {
		$schema = ['type' => 'object', 'properties' => ['extra' => ['type' => 'object']]];
		$this->assertSame(['extra' => ['a' => 1]], $this->filter->filter(['extra' => ['a' => 1]], $schema));
	}

	public function testNullableFieldsAcceptNull(): void {
		$schema = ['type' => 'object', 'properties' => ['note' => ['type' => ['string', 'null']]]];
		$this->assertSame(['note' => null], $this->filter->filter(['note' => null], $schema));
	}

	public function testAnyOfKeepsAValueThatMatchesOneOption(): void {
		$schema = ['type' => 'object', 'properties' => ['ref' => ['anyOf' => [['type' => 'integer'], ['type' => 'string']]]]];
		$this->assertSame(['ref' => 'Z-1'], $this->filter->filter(['ref' => 'Z-1'], $schema));
		$this->assertSame([], $this->filter->filter(['ref' => true], $schema));
	}

	public function testAReferenceThatDoesNotResolveDropsTheField(): void {
		$schema = ['type' => 'object', 'properties' => ['x' => ['$ref' => '#/$defs/missing']]];
		$this->assertSame([], $this->filter->filter(['x' => 'y'], $schema));
	}

	public function testASelfReferencingSchemaDoesNotRecurseForever(): void {
		$schema = ['$defs' => ['node' => ['type' => 'object', 'properties' => ['child' => ['$ref' => '#/$defs/node']]]], '$ref' => '#/$defs/node'];
		$deep = [];
		for ($i = 0; $i < 50; $i++) {
			$deep = ['child' => $deep];
		}
		$this->assertIsArray($this->filter->filter($deep, $schema));
	}
}
