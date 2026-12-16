<?php

declare(strict_types=1);

namespace OCA\Epistola\Tests\Support;

use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * An [IAppConfig] that keeps values in memory, for the few methods the app uses.
 * The interface is too large to implement by hand; a stub with callbacks keeps
 * the test about behaviour rather than about which call was made.
 */
final class InMemoryAppConfig {
	/** @var array<string, mixed> */
	public array $values = [];
	/** @var array<string, bool> */
	public array $sensitive = [];

	public static function create(TestCase $test): array {
		$store = new self();
		$builder = new \ReflectionMethod(TestCase::class, 'createStub');
		/** @var IAppConfig&\PHPUnit\Framework\MockObject\Stub $config */
		$config = $builder->invoke($builder->isStatic() ? null : $test, IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = '') => is_string($store->values["$app/$key"] ?? null) ? $store->values["$app/$key"] : $default);
		$config->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0) => is_int($store->values["$app/$key"] ?? null) ? $store->values["$app/$key"] : $default);
		$config->method('getValueArray')->willReturnCallback(fn (string $app, string $key, array $default = []) => is_array($store->values["$app/$key"] ?? null) ? $store->values["$app/$key"] : $default);
		$set = function (string $app, string $key, mixed $value, bool $lazy = false, bool $sensitive = false) use ($store): bool {
			$store->values["$app/$key"] = $value;
			$store->sensitive["$app/$key"] = $sensitive;
			return true;
		};
		$config->method('setValueString')->willReturnCallback($set);
		$config->method('setValueInt')->willReturnCallback($set);
		$config->method('setValueArray')->willReturnCallback($set);
		$config->method('deleteKey')->willReturnCallback(function (string $app, string $key) use ($store): void {
			unset($store->values["$app/$key"]);
		});
		return [$config, $store];
	}
}
