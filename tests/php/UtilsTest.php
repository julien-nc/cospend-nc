<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Cospend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UtilsTest extends TestCase {

	/**
	 * @return void
	 */
	public function testHexToRgb(): void {
		$this->assertEquals(
			[
				'r' => 255,
				'g' => 0,
				'b' => 0,
			],
			Utils::hexToRgb('#ff0000')
		);
		$this->assertEquals(
			[
				'r' => 213,
				'g' => 148,
				'b' => 14,
			],
			Utils::hexToRgb('#d5940e')
		);
		$this->assertSame(['r' => 213, 'g' => 148, 'b' => 14], Utils::hexToRgb('D5940E'));
		$this->assertSame(['r' => 170, 'g' => 187, 'b' => 204], Utils::hexToRgb('#abc'));
		$this->assertSame(['r' => 255, 'g' => 0, 'b' => 0], Utils::hexToRgb('f00'));
	}

	public function testHexToRgbInvalid(): void {
		foreach (['', '#', '#ff00', '#ff00000', '#zzzzzz', '##ff0000', "#ff0000\n", ' #ff0000'] as $color) {
			$this->assertFalse(Utils::isHexColor($color), $color);
			$this->assertNull(Utils::hexToRgb($color), $color);
		}
		foreach (['abc', '#abc', 'aabbcc', '#AABBCC'] as $color) {
			$this->assertTrue(Utils::isHexColor($color), $color);
		}
	}

	/**
	 * @return void
	 */
	public function testSlugify(): void {
		$this->assertEquals('test-string', Utils::slugify('  test string '));
		$this->assertEquals('t-est-string', Utils::slugify('t Est STRING'));
		$this->assertEquals('test_string', Utils::slugify('test&STRING'));
		$this->assertEquals('oeaeue', Utils::slugify('Öäü'));
	}

	public static function slugifyProvider(): array {
		return [
			'accents' => ['Mon Projet Été 2026', 'mon-projet-ete-2026'],
			'ligatures' => ['Ærøskøbing', 'aeroskobing'],
			'vietnamese, đ is d' => ['Đà Nẵng', 'da-nang'],
			'cyrillic' => ['Москва', 'moskva'],
			'fullwidth digits' => ['１２３', '123'],
			'multi-character replacements' => ['Straße © 2026', 'strasse-_c_-2026'],
			'myanmar sequence replaced per character' => ['ို', 'iu'],
			'surrounding dashes' => ['  --a--b--  ', 'a-b'],
			'empty' => ['', ''],
		];
	}

	#[DataProvider(methodName: 'slugifyProvider')]
	public function testSlugifyTransliteration(string $input, string $expected): void {
		$this->assertSame($expected, Utils::slugify($input));
		// the replacement map is cached, a second call must give the same result
		$this->assertSame($expected, Utils::slugify($input));
	}
}
