<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Service;

use OCA\Webforms\Access\FormAccess;
use OCA\Webforms\Access\Role;
use OCA\Webforms\Db\Pin;
use OCA\Webforms\Db\PinMapper;
use OCA\Webforms\Exception\ForbiddenException;
use OCA\Webforms\Exception\NotFoundException;
use OCA\Webforms\Exception\ValidationException;
use OCA\Webforms\Forms\DashboardRows;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;

/**
 * The forms a person pinned to their Dashboard (docs/SCHEMA.md section 26.2). A pin is the person's own and
 * changes nothing about who can open the form, so any role may pin, with either target.
 */
class PinService {
	public function __construct(
		private readonly PinMapper $pins,
		private readonly FormAccess $access,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * Pin a form, or change what an existing pin does. A new pin goes last.
	 *
	 * @return array{target: string, position: int}
	 * @throws NotFoundException no such form for this person
	 * @throws ForbiddenException
	 * @throws ValidationException
	 */
	public function pin(string $userId, int $formId, string $target): array {
		if (!Pin::isTarget($target)) {
			throw new ValidationException([['code' => 'pin_target_invalid', 'path' => 'target']]);
		}
		$form = $this->access->require($userId, $formId, Role::REVIEWER);
		$existing = $this->pins->findOne($userId, $form->getId());
		if ($existing !== null) {
			$existing->setTarget($target);
			$this->pins->update($existing);
			return ['target' => $existing->getTarget(), 'position' => $existing->getPosition()];
		}

		// Pins of forms the person can no longer open do not count against the limit (section 26.4).
		$visible = $this->visibleIds($userId);
		$all = $this->pins->findByUser($userId);
		$counted = 0;
		$last = 0;
		foreach ($all as $other) {
			$last = max($last, $other->getPosition());
			if (isset($visible[$other->getFormId()])) {
				$counted++;
			}
		}
		if ($counted >= DashboardRows::MAX_PINS) {
			throw new ValidationException([['code' => 'pin_limit', 'path' => '']]);
		}

		$pin = new Pin();
		$pin->setUserId($userId);
		$pin->setFormId($form->getId());
		$pin->setTarget($target);
		$pin->setPosition($last + 1);
		$pin->setCreatedAt($this->time->getTime());
		try {
			$pin = $this->pins->insert($pin);
		} catch (Exception $e) {
			// Two taps at the same moment and the other one wrote first: the pin is there, as it should be.
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$pin = $this->pins->findOne($userId, $form->getId()) ?? $pin;
		}
		return ['target' => $pin->getTarget(), 'position' => $pin->getPosition()];
	}

	/**
	 * Take a form off the person's Dashboard. It only deletes their own pin, so it asks for no role: someone
	 * who lost access to a form can still tidy up.
	 */
	public function unpin(string $userId, int $formId): void {
		$this->pins->deleteOne($userId, $formId);
	}

	/**
	 * Set the order of the pins the person can see. The list has to be exactly those forms.
	 *
	 * @param list<int> $formIds
	 * @throws ValidationException
	 */
	public function reorder(string $userId, array $formIds): void {
		$visible = $this->visibleIds($userId);
		$mine = [];
		foreach ($this->pins->findByUser($userId) as $pin) {
			if (isset($visible[$pin->getFormId()])) {
				$mine[$pin->getFormId()] = $pin;
			}
		}
		$given = array_values(array_unique($formIds));
		$expected = array_keys($mine);
		sort($expected);
		$check = $given;
		sort($check);
		if (count($given) !== count($formIds) || $check !== $expected) {
			throw new ValidationException([['code' => 'pin_order_invalid', 'path' => 'formIds']]);
		}
		foreach ($given as $index => $formId) {
			$pin = $mine[$formId];
			if ($pin->getPosition() !== $index + 1) {
				$pin->setPosition($index + 1);
				$this->pins->update($pin);
			}
		}
	}

	/**
	 * @return array<int, true>
	 */
	private function visibleIds(string $userId): array {
		$ids = [];
		foreach ($this->access->accessible($userId) as $item) {
			$ids[$item['form']->getId()] = true;
		}
		return $ids;
	}
}
