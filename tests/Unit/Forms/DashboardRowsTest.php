<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Tests\Unit\Forms;

use OCA\Webforms\Forms\Availability;
use OCA\Webforms\Forms\DashboardRows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the Dashboard widgets decide (docs/SCHEMA.md section 26).
 */
final class DashboardRowsTest extends TestCase {
	public function testRecentResponsesSkipsArchivedFormsAndFormsInAFolderThatIsSwitchedOff(): void {
		$forms = [
			['id' => 1, 'archived' => false],
			['id' => 2, 'archived' => true],
			['id' => 3, 'archived' => false],
			['id' => 4, 'archived' => false],
		];
		// Form 3 is in folder 10, which is off. Form 4 is in folder 11, which is on.
		self::assertSame([1, 4], DashboardRows::responseFormIds($forms, [3 => 10, 4 => 11], [10 => true]));
	}

	public function testAFormInNoFolderIsAlwaysIncluded(): void {
		// Even when every folder is off, a form that is in none stays in (section 26.3).
		self::assertSame([5], DashboardRows::responseFormIds([['id' => 5, 'archived' => false]], [], [1 => true, 2 => true]));
	}

	public function testAFolderThatIsOffOnlyHidesItsOwnForms(): void {
		$forms = [['id' => 1, 'archived' => false], ['id' => 2, 'archived' => false]];
		self::assertSame([2], DashboardRows::responseFormIds($forms, [1 => 7], [7 => true]));
	}

	public function testALimitStaysWithinWhatIsAllowed(): void {
		self::assertSame(7, DashboardRows::limit(7));
		self::assertSame(DashboardRows::MAX_RESPONSES, DashboardRows::limit(10000));
		self::assertSame(1, DashboardRows::limit(0));
		self::assertSame(1, DashboardRows::limit(-5));
	}

	public function testAResponseIsNewWhenItCameAfterThePersonLastLooked(): void {
		self::assertTrue(DashboardRows::isNew(100, null), 'Never opened: everything is new.');
		self::assertTrue(DashboardRows::isNew(101, 100));
		self::assertFalse(DashboardRows::isNew(100, 100));
		self::assertFalse(DashboardRows::isNew(99, 100));
	}

	public function testAResponsesPinSaysHowManyAreNewOrHowManyThereAre(): void {
		$row = DashboardRows::pinnedRow('responses', false, 'published', Availability::OPEN, false, true, 3, 40, null);
		self::assertSame(['open' => 'responses', 'label' => 'new', 'count' => 3, 'at' => null], $row);
		$row = DashboardRows::pinnedRow('responses', false, 'published', Availability::OPEN, false, true, 0, 40, null);
		self::assertSame(['open' => 'responses', 'label' => 'responses', 'count' => 40, 'at' => null], $row);
	}

	public function testAResponsesPinStaysOnResponsesWhateverTheFormIsDoing(): void {
		foreach (['draft', 'published', 'closed'] as $status) {
			foreach ([null, Availability::OPEN, Availability::ENDED, Availability::FULL] as $state) {
				self::assertSame('responses', DashboardRows::pinnedRow('responses', true, $status, $state, false, true, 0, 0, null)['open']);
			}
		}
	}

	/**
	 * @return iterable<string, array{bool, string, string|null, bool, bool, string, string}>
	 */
	public static function quickEntry(): iterable {
		// canEdit, status, availability, waitlist, hasAddress, opens, label
		yield 'open' => [false, 'published', Availability::OPEN, false, true, 'form', 'fill_in'];
		yield 'open, editor' => [true, 'published', Availability::OPEN, false, true, 'form', 'fill_in'];
		yield 'draft, editor goes to the builder' => [true, 'draft', null, false, false, 'builder', 'draft'];
		yield 'draft, reviewer cannot open the builder' => [false, 'draft', null, false, false, 'responses', 'draft'];
		yield 'closed by hand' => [true, 'closed', Availability::OPEN, false, true, 'responses', 'closed'];
		yield 'ended' => [false, 'published', Availability::ENDED, false, true, 'responses', 'closed'];
		yield 'not open yet' => [false, 'published', Availability::SCHEDULED, false, true, 'responses', 'opens'];
		yield 'full' => [false, 'published', Availability::FULL, false, true, 'responses', 'full'];
		yield 'full with a waiting list can still be filled in' => [false, 'published', Availability::FULL, true, true, 'form', 'fill_in'];
	}

	#[DataProvider('quickEntry')]
	public function testQuickEntryNeverGivesALinkThatLeadsNowhere(bool $canEdit, string $status, ?string $state, bool $waitlist, bool $hasAddress, string $opens, string $label): void {
		$row = DashboardRows::pinnedRow('form', $canEdit, $status, $state, $waitlist, $hasAddress, 0, 12, 1_800_000_000);
		self::assertSame($opens, $row['open']);
		self::assertSame($label, $row['label']);
	}

	public function testAScheduledFormSaysWhenItOpens(): void {
		$row = DashboardRows::pinnedRow('form', false, 'published', Availability::SCHEDULED, false, true, 0, 0, 1_800_000_000);
		self::assertSame(1_800_000_000, $row['at']);
	}

	public function testAPublishedFormWithNoAddressFallsBackToItsResponses(): void {
		$row = DashboardRows::pinnedRow('form', true, 'published', Availability::OPEN, false, false, 2, 9, null);
		self::assertSame('responses', $row['open']);
		self::assertSame('new', $row['label']);
	}

	public function testALimitOfPinsIsTwenty(): void {
		self::assertSame(20, DashboardRows::MAX_PINS);
	}
}
