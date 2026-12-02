<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Tests\Unit\Actions;

use OCA\Webforms\Actions\ActionContext;
use OCA\Webforms\Actions\ActionFailed;
use OCA\Webforms\Actions\ActionPlanner;
use OCA\Webforms\Actions\ActionRunner;
use OCA\Webforms\Actions\Ports\AccountPort;
use OCA\Webforms\Actions\Ports\DeckFailure;
use OCA\Webforms\Actions\Ports\DeckPort;
use OCA\Webforms\Actions\Ports\HttpPort;
use OCA\Webforms\Actions\Ports\LinkPort;
use OCA\Webforms\Actions\Ports\MailPort;
use OCA\Webforms\Actions\Ports\SecretPort;
use OCA\Webforms\Rules\RuleEngine;
use PHPUnit\Framework\TestCase;

final class ActionRunnerDeckTest extends TestCase {
	private FakeDeck $deck;

	protected function setUp(): void {
		$this->deck = new FakeDeck();
	}

	private function runner(?DeckPort $deck, bool $links = true): ActionRunner {
		$mail = new class implements MailPort {
			public function send(string $to, string $subject, string $body, ?string $html = null, ?string $replyTo = null, ?string $fromName = null): void {
			}
		};
		$http = new class implements HttpPort {
			public function postJson(string $url, string $body, array $headers, int $timeoutSeconds): int {
				return 200;
			}
		};
		$secrets = new class implements SecretPort {
			public function get(int $formId, string $ref): ?string {
				return null;
			}
		};
		$accounts = new class implements AccountPort {
			public function emailOf(string $userId): ?string {
				return null;
			}
		};
		$link = new class implements LinkPort {
			public function responseUrl(int $formId, int $entryId): string {
				return 'https://cloud.example.com/index.php/apps/webforms/#/f/' . $formId . '/responses/' . $entryId;
			}
		};
		return new ActionRunner($mail, $http, $secrets, $accounts, null, null, $deck, $links ? $link : null);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function context(array $data): ActionContext {
		return new ActionContext(
			formId: 12, versionId: 3, entryId: 457, logId: 1, userId: null, submittedAt: 1794700000,
			fields: [
				'f_company' => ['type' => 'text', 'label' => 'Company'],
				'f_need' => ['type' => 'textarea', 'label' => 'What they need'],
				'f_follow' => ['type' => 'date', 'label' => 'Follow up'],
			],
			data: $data, now: 1794700100, ownerId: 'ada',
		);
	}

	/** @return array<string, mixed> */
	private function action(): array {
		return ['id' => 'act_deck', 'type' => 'deck', 'boardId' => 13, 'stackId' => 58, 'title' => '{f_company}'];
	}

	public function testAddsACardAsTheOwner(): void {
		$this->runner($this->deck)->run($this->action(), $this->context(['f_company' => 'Acme', 'f_need' => 'A site']));
		$this->assertCount(1, $this->deck->cards);
		$card = $this->deck->cards[0];
		$this->assertSame([13, 58, 'Acme'], [$card['board'], $card['stack'], $card['title']]);
		$this->assertSame('ada', $card['user']);
		$this->assertNull($card['due']);
		$this->assertSame([], $card['labels']);
	}

	public function testTheDescriptionIsEveryAnswerAndALinkWhenNoneIsWritten(): void {
		$this->runner($this->deck)->run($this->action(), $this->context(['f_company' => 'Acme', 'f_need' => 'A site']));
		$this->assertSame("Company: Acme\nWhat they need: A site\n\n[Open the response](https://cloud.example.com/index.php/apps/webforms/#/f/12/responses/457)", $this->deck->cards[0]['description']);
	}

	public function testALinkCanBePlacedAnywhereInAWrittenDescription(): void {
		$action = $this->action() + ['description' => "{f_need}\nOpen: {response_link}"];
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme', 'f_need' => 'A site']));
		$this->assertSame("A site\nOpen: [Open the response](https://cloud.example.com/index.php/apps/webforms/#/f/12/responses/457)", $this->deck->cards[0]['description']);
	}

	public function testAWrittenDescriptionWithoutTheLinkHasNone(): void {
		$action = $this->action() + ['description' => '{f_need}'];
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme', 'f_need' => 'A site']));
		$this->assertSame('A site', $this->deck->cards[0]['description']);
	}

	public function testWithoutAnAddressThePlaceholderIsLeftOutAndNothingBreaks(): void {
		$this->runner($this->deck, false)->run($this->action(), $this->context(['f_company' => 'Acme', 'f_need' => 'A site']));
		$this->assertSame("Company: Acme\nWhat they need: A site", $this->deck->cards[0]['description']);
	}

	public function testAFieldNamedLikeThePlaceholderKeepsItsOwnMeaning(): void {
		$context = new ActionContext(
			formId: 12, versionId: 3, entryId: 457, logId: 1, userId: null, submittedAt: 1794700000,
			fields: ['response_link' => ['type' => 'text', 'label' => 'Link']],
			data: ['response_link' => 'mine'], now: 1794700100, ownerId: 'ada',
		);
		$action = ['id' => 'act_deck', 'type' => 'deck', 'boardId' => 13, 'stackId' => 58, 'title' => 'x', 'description' => '{response_link}'];
		$this->runner($this->deck)->run($action, $context);
		$this->assertSame('mine', $this->deck->cards[0]['description']);
	}

	public function testAWrittenDescriptionUsesPlaceholders(): void {
		$action = $this->action() + ['description' => "Needs: {f_need}\n\n{all_fields}"];
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme', 'f_need' => 'A site']));
		$this->assertSame("Needs: A site\n\nCompany: Acme\nWhat they need: A site", $this->deck->cards[0]['description']);
	}

	public function testTheTitleIsOneLineAndNeverEmpty(): void {
		$this->runner($this->deck)->run($this->action(), $this->context(['f_company' => "Acme\nInc"]));
		$this->assertSame('Acme Inc', $this->deck->cards[0]['title']);

		$this->runner($this->deck)->run($this->action(), $this->context([]));
		$this->assertSame('Response 457', $this->deck->cards[1]['title']);
	}

	public function testALongTitleIsCutToWhatDeckTakes(): void {
		$this->runner($this->deck)->run($this->action(), $this->context(['f_company' => str_repeat('é', 400)]));
		$this->assertSame(255, mb_strlen($this->deck->cards[0]['title']));
	}

	public function testTheDueDateComesFromADateField(): void {
		$action = $this->action() + ['due' => 'f_follow'];
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme', 'f_follow' => '2026-12-24']));
		$this->assertSame('2026-12-24', $this->deck->cards[0]['due']);

		// A date and time gives its day, and an empty or odd answer gives none.
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme', 'f_follow' => '2026-12-24T09:30']));
		$this->assertSame('2026-12-24', $this->deck->cards[1]['due']);
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme', 'f_follow' => 'soon']));
		$this->assertNull($this->deck->cards[2]['due']);
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme']));
		$this->assertNull($this->deck->cards[3]['due']);
	}

	public function testLabelsAreHandedOnAsNumbers(): void {
		$action = $this->action() + ['labels' => [4, 'x', 7]];
		$this->runner($this->deck)->run($action, $this->context(['f_company' => 'Acme']));
		$this->assertSame([4, 7], $this->deck->cards[0]['labels']);
	}

	public function testMissingDeckIsRetryable(): void {
		foreach ([null, new FakeDeck(available: false)] as $port) {
			try {
				$this->runner($port)->run($this->action(), $this->context(['f_company' => 'Acme']));
				$this->fail('expected a failure');
			} catch (ActionFailed $e) {
				$this->assertSame('deck_unavailable', $e->getMessage());
				$this->assertTrue($e->retryable);
			}
		}
	}

	public function testDeckRefusalsKeepTheirRetryability(): void {
		foreach ([['deck_forbidden', false], ['deck_not_found', false], ['deck_archived', false], ['deck_error', true]] as [$reason, $retry]) {
			$this->deck->failure = new DeckFailure($reason, $retry);
			try {
				$this->runner($this->deck)->run($this->action(), $this->context(['f_company' => 'Acme']));
				$this->fail('expected a failure');
			} catch (ActionFailed $e) {
				$this->assertSame($reason, $e->getMessage());
				$this->assertSame($retry, $e->retryable);
			}
		}
	}

	public function testABadActionIsNotRetried(): void {
		foreach ([['boardId' => 0], ['stackId' => 'x'], ['title' => 5]] as $change) {
			try {
				$this->runner($this->deck)->run($change + $this->action(), $this->context(['f_company' => 'Acme']));
				$this->fail('expected a failure');
			} catch (ActionFailed $e) {
				$this->assertSame('deck_bad_action', $e->getMessage());
				$this->assertFalse($e->retryable);
			}
		}
		$this->assertSame([], $this->deck->cards);
	}

	public function testItIsQueuedWithTheOtherAfterSubmitActions(): void {
		$planner = new ActionPlanner(new RuleEngine());
		$plan = $planner->plan(['fields' => [], 'actions' => [$this->action()]], [], ActionPlanner::ON_CONFIRMED);
		$this->assertSame(['act_deck'], $plan['queue']);
	}
}

final class FakeDeck implements DeckPort {
	/** @var list<array{board: int, stack: int, title: string, description: string, due: ?string, labels: list<int>, user: string}> */
	public array $cards = [];

	public ?DeckFailure $failure = null;

	public function __construct(private readonly bool $available = true) {
	}

	public function isAvailable(): bool {
		return $this->available;
	}

	public function writableBoards(string $userId): array {
		return [['id' => 13, 'title' => 'Leads', 'color' => '0082c9']];
	}

	public function board(int $boardId, string $userId): array {
		return $this->failure === null
			? ['stacks' => [['id' => 58, 'title' => 'New']], 'labels' => [['id' => 4, 'title' => 'Hot', 'color' => 'ff0000']]]
			: throw $this->failure;
	}

	public function addCard(int $boardId, int $stackId, string $title, string $description, ?string $due, array $labelIds, string $userId): int {
		if ($this->failure !== null) {
			throw $this->failure;
		}
		$this->cards[] = ['board' => $boardId, 'stack' => $stackId, 'title' => $title, 'description' => $description, 'due' => $due, 'labels' => $labelIds, 'user' => $userId];
		return count($this->cards);
	}
}
