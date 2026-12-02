<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Service;

use OCA\Webforms\Actions\Adapter\NextcloudSecrets;
use OCA\Webforms\Actions\Ports\DeckFailure;
use OCA\Webforms\Actions\Ports\DeckPort;
use OCA\Webforms\Actions\Ports\TablesFailure;
use OCA\Webforms\Actions\CsvFile;
use OCA\Webforms\Actions\Ports\ResponseFilesPort;
use OCA\Webforms\Actions\Ports\TablesPort;
use OCA\Webforms\Actions\TablesValue;
use OCA\Webforms\Db\ActionLogMapper;
use OCA\Webforms\Event\EntryDeletedEvent;
use OCA\Webforms\Event\EntryStatusChangedEvent;
use OCA\Webforms\Event\EventPayload;
use OCA\Webforms\Event\EventPublisher;
use OCA\Webforms\Event\FormPublishedEvent;
use OCA\Webforms\Event\FormStatusChangedEvent;
use OCA\Webforms\Db\Entry;
use OCA\Webforms\Access\FormAccess;
use OCA\Webforms\Access\Role;
use OCA\Webforms\Db\EntryMapper;
use OCA\Webforms\Db\Form;
use OCA\Webforms\Forms\CsvExporter;
use OCA\Webforms\Forms\EntryFilter;
use OCA\Webforms\Forms\EntrySummary;
use OCA\Webforms\Db\FormMapper;
use OCA\Webforms\Db\FolderFormMapper;
use OCA\Webforms\Db\PinMapper;
use OCA\Webforms\Db\FormSeenMapper;
use OCA\Webforms\Db\FormShare;
use OCA\Webforms\Db\FormShareMapper;
use OCA\Webforms\Db\FormTemplate;
use OCA\Webforms\Db\FormTemplateMapper;
use OCA\Webforms\Forms\TemplateCatalog;
use OCA\Webforms\Forms\TemplateDescription;
use OCA\Webforms\Forms\TemplateText;
use OCA\Webforms\Db\Version;
use OCA\Webforms\Db\VersionMapper;
use OCA\Webforms\Exception\DraftConflictException;
use OCA\Webforms\Exception\ForbiddenException;
use OCA\Webforms\Exception\NotFoundException;
use OCA\Webforms\Forms\ImageSource;
use OCA\Webforms\Forms\UploadPolicy;
use OCA\Webforms\Uploads\Ports\OwnerImagePort;
use OCA\Webforms\Rules\FieldType;
use OCA\Webforms\Uploads\UploadRejected;
use OCA\Webforms\Uploads\UploadService;
use OCA\Webforms\Exception\ValidationException;
use OCA\Webforms\Forms\DefinitionValidator;
use OCA\Webforms\Forms\FormBackup;
use OCA\Webforms\Forms\Destinations;
use OCA\Webforms\Forms\FormPackage;
use OCA\Webforms\Forms\NewFormDefaults;
use OCA\Webforms\Settings\UserPreferences;
use OCA\Webforms\Forms\JsonShape;
use OCA\Webforms\Forms\ReadingCopy;
use OCA\Webforms\Forms\RetiredIds;
use OCA\Webforms\Forms\Availability;
use OCA\Webforms\Forms\ShareSettings;
use OCA\Webforms\Settings\StatusSettings;
use OCA\Webforms\Settings\TemplateSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;

/**
 * Owner-side form management: drafts, publishing, status, entries
 * (docs/SCHEMA.md section 8). Every method takes the acting user id and treats
 * forms owned by someone else as missing.
 */
class FormService {
	public const MAX_DEFINITION_BYTES = 512 * 1024;
	/** Templates one person may keep. */
	public const MAX_TEMPLATES = 50;
	/** Templates the administrator may keep for everyone. */
	public const MAX_SERVER_TEMPLATES = 100;
	public const MAX_PAGE_SIZE = 100;
	/** Selected responses in one bulk delete (they travel in the request). */
	public const MAX_BULK_IDS = 500;
	/** Responses one filtered bulk delete may remove. */
	public const MAX_BULK_MATCHES = 5000;
	public const MAX_NOTE = 4000;
	/** The length of a password on a link (docs/SCHEMA.md section 18.5). */
	public const MIN_LINK_PASSWORD = 6;
	public const MAX_LINK_PASSWORD = 200;

	public function __construct(
		private readonly FormMapper $forms,
		private readonly VersionMapper $versions,
		private readonly EntryMapper $entries,
		private readonly ActionLogMapper $actionLog,
		private readonly DefinitionValidator $validator,
		private readonly ITimeFactory $time,
		private readonly ISecureRandom $random,
		private readonly NextcloudSecrets $secrets,
		private readonly UploadService $uploads,
		private readonly EventPublisher $events,
		private readonly TablesPort $tables,
		private readonly PolicyService $policy,
		private readonly EntryQueryService $query,
		private readonly ResponseFilesPort $responseFiles,
		private readonly StatusSettings $statuses,
		private readonly OwnerImagePort $images,
		private readonly UserPreferences $preferences,
		private readonly IHasher $hasher,
		private readonly FormAccess $access,
		private readonly FormShareMapper $shares,
		private readonly FormSeenMapper $seen,
		private readonly FormTemplateMapper $templates,
		private readonly TemplateCatalog $catalog,
		private readonly TemplateSettings $templateSettings,
		private readonly FolderFormMapper $folderForms,
		private readonly DeckPort $deck,
		private readonly PinMapper $pins,
	) {
	}

	/**
	 * @return list<Form>
	 */
	public function list(string $userId): array {
		return $this->forms->findByOwner($userId);
	}

	/**
	 * The forms the person can open as the list shows them: their own and the ones shared with them, each
	 * with their role, and whether its draft differs from what is published (docs/SCHEMA.md section 22.3).
	 * The published versions and the counts are read in a few queries, not one per form.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listForDisplay(string $userId): array {
		$access = $this->access->accessible($userId);
		$ids = array_map(static fn (array $item): int => $item['form']->getId(), $access);
		$versionIds = [];
		foreach ($access as $item) {
			if ($item['form']->getLatestVersionId() !== null) {
				$versionIds[] = $item['form']->getLatestVersionId();
			}
		}
		$versions = $this->versions->findByIds($versionIds);
		$counts = $this->entries->countByForms($ids);
		$waiting = $ids === [] ? [] : $this->entries->countWaitlistedByForms($ids);
		$new = $ids === [] ? [] : $this->entries->countNewForUser($userId, $ids);
		$seen = $this->seen->forForms($userId, $ids);
		$folders = $this->folderForms->forForms($userId, $ids);
		$pins = [];
		foreach ($this->pins->findByUser($userId) as $pin) {
			$pins[$pin->getFormId()] = ['target' => $pin->getTarget(), 'position' => $pin->getPosition()];
		}
		$names = [];
		$result = [];
		foreach ($access as ['form' => $form, 'role' => $role, 'direct' => $direct]) {
			$latest = $versions[$form->getLatestVersionId() ?? 0] ?? null;
			$names[$form->getOwnerId()] ??= $this->access->displayName($form->getOwnerId());
			$data = $this->describe($form, $latest, $counts[$form->getId()] ?? 0, $waiting[$form->getId()] ?? 0, $new[$form->getId()] ?? 0, $role, $direct, $seen[$form->getId()] ?? null, $names[$form->getOwnerId()]);
			if ($role->atLeast(Role::EDITOR)) {
				$data['hasUnpublishedChanges'] = $latest === null ? true : $this->differs($form, $latest);
			}
			// The person's own folder for it (docs/SCHEMA.md section 24).
			$data['folderId'] = $folders[$form->getId()] ?? null;
			// Their own pin on the Dashboard, or null (docs/SCHEMA.md section 26).
			$data['pin'] = $pins[$form->getId()] ?? null;
			$result[] = $data;
		}
		return $result;
	}

	/**
	 * The form, if the person has at least this role on it (docs/SCHEMA.md section 22.3). Every call that
	 * touches a form says which role it needs, so the table in section 22.1 is the only place that decides.
	 *
	 * @throws NotFoundException the person has no role on the form, so it is not there for them
	 * @throws ForbiddenException they have a lower role than the call needs
	 */
	public function get(string $userId, int $id, Role $needs): Form {
		return $this->access->require($userId, $id, $needs);
	}

	/**
	 * @param bool $withDefaults start from the person's own defaults for new forms (docs/SCHEMA.md section
	 *        16.1). An import turns this off: the file brings its own settings.
	 */
	public function create(string $userId, string $title, bool $withDefaults = true): Form {
		if (!$this->policy->canCreate($userId)) {
			// Existing forms keep working: only making new ones (or importing) is limited to the creator groups.
			throw new ValidationException([['code' => 'create_not_allowed', 'path' => '']]);
		}
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 255) {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'title']]);
		}

		$now = $this->time->getTime();
		$form = new Form();
		$form->setOwnerId($userId);
		$form->setTitle($title);
		$settings = $withDefaults ? NewFormDefaults::settings($this->preferences->forUser($userId)) : [];
		$form->setDraft($this->encode([
			'schemaVersion' => DefinitionValidator::SCHEMA_VERSION,
			'title' => $title,
			'settings' => $settings === [] ? new \stdClass() : $settings,
			'fields' => new \stdClass(),
			'pages' => [['id' => 'p_1', 'title' => null, 'rows' => []]],
			'rules' => [],
			'actions' => [],
		]));
		$form->setRetiredIds('[]');
		$form->setStatus(Form::STATUS_UNPUBLISHED);
		$form->setCreatedAt($now);
		$form->setUpdatedAt($now);
		return $this->forms->insert($form);
	}

	/**
	 * The form as an export file (docs/SCHEMA.md section 13): its draft, or its latest published version.
	 *
	 * @return array{package: array<string, mixed>, filename: string}
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function exportForm(string $userId, int $id, string $source): array {
		$form = $this->get($userId, $id, Role::EDITOR);
		if ($source === FormPackage::SOURCE_PUBLISHED) {
			$latestId = $form->getLatestVersionId();
			if ($latestId === null) {
				throw new ValidationException([['code' => 'not_published_yet', 'path' => 'source']]);
			}
			$definition = $this->versions->find($latestId)->getDefinitionArray();
		} elseif ($source === FormPackage::SOURCE_DRAFT) {
			$definition = $form->getDraftDefinition();
		} else {
			throw new ValidationException([['code' => 'source_invalid', 'path' => 'source']]);
		}

		$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($form->getTitle())), '-');
		return [
			'package' => FormPackage::build($definition, $source, $this->time->getTime()),
			'filename' => ($slug !== '' ? $slug : 'form') . '.webforms.json',
		];
	}

	/**
	 * Every form the person owns, archived ones too, as one zip of export files (docs/SCHEMA.md section 13.1).
	 *
	 * @return array{bytes: string, filename: string}
	 * @throws \RuntimeException when the zip cannot be made
	 */
	public function backup(string $userId): array {
		$items = [];
		foreach ($this->forms->findByOwner($userId) as $form) {
			$published = null;
			$latestId = $form->getLatestVersionId();
			if ($latestId !== null) {
				try {
					$published = $this->versions->find($latestId)->getDefinitionArray();
				} catch (NotFoundException) {
					// A missing version leaves the draft, which is still worth keeping.
				}
			}
			$items[] = ['id' => $form->getId(), 'title' => $form->getTitle(), 'draft' => $form->getDraftDefinition(), 'published' => $published];
		}
		$now = $this->time->getTime();
		return ['bytes' => FormBackup::zip(FormBackup::files($items, $now)), 'filename' => FormBackup::filename($now)];
	}

	/**
	 * Create a new draft form from an export file. It never touches an existing form. The definition goes
	 * through the normal draft save, so problems come back as warnings and publishing stays the gate.
	 *
	 * @param array<string, mixed> $package
	 * @return array{form: Form, errors: list<array{code: string, path: string}>}
	 * @throws ValidationException
	 */
	public function importForm(string $userId, array $package): array {
		$definition = FormPackage::parse($package);
		$title = $definition['title'] ?? null;
		if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 255) {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'definition.title']]);
		}

		return $this->createFromDefinition($userId, trim($title), $definition);
	}

	/**
	 * A new draft form with the same fields, layout, rules and actions as the draft of one the person
	 * owns (docs/SCHEMA.md section 13.2). Nothing else comes along: not the responses, the published
	 * versions, the link, the custom address, the password or the webhook secrets, so the copy is a draft
	 * that is not shared with anyone until it is published.
	 *
	 * @param string $title the name of the copy; empty falls back to "Copy of" and the original name
	 * @return array{form: Form, errors: list<array{code: string, path: string}>}
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function duplicateForm(string $userId, int $id, string $title = ''): array {
		$source = $this->get($userId, $id, Role::EDITOR);
		$title = trim($title);
		if ($title === '') {
			$title = 'Copy of ' . $source->getTitle();
		}
		// A copy of a form with a very long title still has to fit.
		$title = mb_substr($title, 0, 255);
		$definition = FormPackage::withoutSecrets($source->getDraftDefinition());
		$definition['title'] = $title;
		return $this->createFromDefinition($userId, $title, $definition);
	}

	/**
	 * The templates the person can start from: the starter ones that ship with the app (except the ones the
	 * administrator hid), the ones the administrator made for everyone, and their own (docs/SCHEMA.md section
	 * 13.4).
	 *
	 * @return array{bundled: list<array<string, mixed>>, shared: list<array<string, mixed>>, own: list<array<string, mixed>>}
	 */
	public function listTemplates(string $userId): array {
		$bundled = TemplateCatalog::withoutHidden($this->catalog->all(), $this->templateSettings->hidden());
		return [
			'bundled' => $bundled,
			'shared' => $this->describeTemplates($this->templates->findServerWide(), 's:'),
			'own' => $this->describeTemplates($this->templates->findByOwner($userId), 'u:'),
		];
	}

	/**
	 * What the administrator manages: every starter template with whether it is hidden, and the shared ones.
	 *
	 * @return array{bundled: list<array<string, mixed>>, shared: list<array<string, mixed>>}
	 */
	public function listServerTemplates(): array {
		$hidden = $this->templateSettings->hidden();
		$bundled = array_map(
			static fn (array $item): array => $item + ['hidden' => in_array($item['id'], $hidden, true)],
			$this->catalog->all(),
		);
		return ['bundled' => $bundled, 'shared' => $this->describeTemplates($this->templates->findServerWide(), 's:')];
	}

	/**
	 * @param list<FormTemplate> $templates
	 * @return list<array<string, mixed>>
	 */
	private function describeTemplates(array $templates, string $prefix): array {
		$items = [];
		foreach ($templates as $template) {
			$fields = $template->getDefinitionArray()['fields'] ?? [];
			$items[] = [
				'id' => $prefix . $template->getId(),
				'name' => $template->getTitle(),
				'description' => $template->getDescription() ?? '',
				'fieldCount' => is_array($fields) ? count($fields) : 0,
				'updatedAt' => $template->getUpdatedAt(),
			];
		}
		return $items;
	}

	/**
	 * Hide starter templates from everyone, or show them again. Ids that are not starter templates are ignored.
	 *
	 * @param array<mixed> $ids
	 */
	public function setHiddenTemplates(array $ids): void {
		$known = array_column($this->catalog->all(), 'id');
		$this->templateSettings->saveHidden(TemplateSettings::clean($ids, $known));
	}

	/**
	 * A new draft form from a template. Like a copy it brings fields, layout, rules and actions and nothing
	 * else, and the person's own defaults for new forms lay over its settings.
	 *
	 * @param string $templateId `b:<name>` for one that ships with the app, `u:<number>` for the person's own
	 * @param string $title empty keeps the template's own title
	 * @param array<mixed> $strings for a bundled template, English text to its translation (see TemplateText)
	 * @return array{form: Form, errors: list<array{code: string, path: string}>}
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function createFromTemplate(string $userId, string $templateId, string $title = '', array $strings = []): array {
		$number = self::templateNumber($templateId);
		if ($number !== null && str_starts_with($templateId, 'u:')) {
			$definition = $this->templates->findOwned($userId, $number)->getDefinitionArray();
		} elseif ($number !== null && str_starts_with($templateId, 's:')) {
			$definition = $this->templates->findOwned(FormTemplate::SERVER, $number)->getDefinitionArray();
		} else {
			if (in_array($templateId, $this->templateSettings->hidden(), true)) {
				throw new NotFoundException();
			}
			$definition = TemplateText::translate($this->catalog->definition($templateId), $strings);
		}
		$definition = NewFormDefaults::applyTo(FormPackage::withoutSecrets($definition), $this->preferences->forUser($userId));
		$title = trim($title);
		if ($title === '') {
			$own = $definition['title'] ?? null;
			$title = is_string($own) ? trim($own) : '';
		}
		$title = mb_substr($title, 0, 255);
		if ($title === '') {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'title']]);
		}
		$definition['title'] = $title;
		return $this->createFromDefinition($userId, $title, $definition);
	}

	/**
	 * Keep the draft of a form as a template for the person's own later use. Nothing but the definition is
	 * kept, and webhook secrets are left out.
	 *
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function saveAsTemplate(string $userId, int $formId, string $title = '', ?string $description = null): FormTemplate {
		$source = $this->get($userId, $formId, Role::EDITOR);
		$title = trim($title);
		if ($title === '') {
			$title = $source->getTitle();
		}
		if ($title === '' || mb_strlen($title) > 255) {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'title']]);
		}
		$description = TemplateDescription::resolve($description, $source->getDraftDefinition());
		if ($this->templates->countByOwner($userId) >= self::MAX_TEMPLATES) {
			throw new ValidationException([['code' => 'template_limit', 'path' => '']]);
		}
		$definition = FormPackage::withoutSecrets($source->getDraftDefinition());
		$definition['title'] = $title;
		$encoded = $this->encode($definition);
		if (strlen($encoded) > self::MAX_DEFINITION_BYTES) {
			throw new ValidationException([['code' => 'definition_too_large', 'path' => '']]);
		}
		$now = $this->time->getTime();
		$template = new FormTemplate();
		$template->setOwnerId($userId);
		$template->setTitle($title);
		$template->setDescription($description);
		$template->setDefinition($encoded);
		$template->setCreatedAt($now);
		$template->setUpdatedAt($now);
		return $this->templates->insert($template);
	}

	/**
	 * @throws NotFoundException not the person's template, or not there
	 */
	public function deleteTemplate(string $userId, string $templateId): void {
		$number = self::templateNumber($templateId);
		if ($number === null || !str_starts_with($templateId, 'u:')) {
			throw new NotFoundException();
		}
		$this->templates->delete($this->templates->findOwned($userId, $number));
	}

	/**
	 * Keep the draft of one of the administrator's own forms as a template for everyone.
	 *
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function saveServerTemplate(string $adminId, int $formId, string $title = '', ?string $description = null): FormTemplate {
		$source = $this->get($adminId, $formId, Role::EDITOR);
		$title = trim($title) === '' ? $source->getTitle() : trim($title);
		if ($title === '' || mb_strlen($title) > 255) {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'title']]);
		}
		$description = TemplateDescription::resolve($description, $source->getDraftDefinition());
		if ($this->templates->countServerWide() >= self::MAX_SERVER_TEMPLATES) {
			throw new ValidationException([['code' => 'template_limit', 'path' => '']]);
		}
		$definition = FormPackage::withoutSecrets($source->getDraftDefinition());
		$definition['title'] = $title;
		$encoded = $this->encode($definition);
		if (strlen($encoded) > self::MAX_DEFINITION_BYTES) {
			throw new ValidationException([['code' => 'definition_too_large', 'path' => '']]);
		}
		$now = $this->time->getTime();
		$template = new FormTemplate();
		$template->setOwnerId(FormTemplate::SERVER);
		$template->setTitle($title);
		$template->setDescription($description);
		$template->setDefinition($encoded);
		$template->setCreatedAt($now);
		$template->setUpdatedAt($now);
		return $this->templates->insert($template);
	}

	/**
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function renameServerTemplate(string $templateId, string $title, ?string $description = null): FormTemplate {
		$number = self::templateNumber($templateId);
		if ($number === null || !str_starts_with($templateId, 's:')) {
			throw new NotFoundException();
		}
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 255) {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'title']]);
		}
		$template = $this->templates->findOwned(FormTemplate::SERVER, $number);
		$definition = $template->getDefinitionArray();
		$definition['title'] = $title;
		$template->setTitle($title);
		if ($description !== null) {
			$template->setDescription(TemplateDescription::resolve($description, []));
		}
		$template->setDefinition($this->encode($definition));
		$template->setUpdatedAt($this->time->getTime());
		return $this->templates->update($template);
	}

	/**
	 * @throws NotFoundException
	 */
	public function deleteServerTemplate(string $templateId): void {
		$number = self::templateNumber($templateId);
		if ($number === null || !str_starts_with($templateId, 's:')) {
			throw new NotFoundException();
		}
		$this->templates->delete($this->templates->findOwned(FormTemplate::SERVER, $number));
	}

	/** The number in `u:7` or `s:7`, or null for anything else. */
	private static function templateNumber(string $templateId): ?int {
		if (preg_match('/^[us]:([1-9][0-9]{0,17})$/D', $templateId, $m) !== 1) {
			return null;
		}
		return (int)$m[1];
	}

	/**
	 * @param array<string, mixed> $definition
	 * @return array{form: Form, errors: list<array{code: string, path: string}>}
	 * @throws ValidationException
	 */
	private function createFromDefinition(string $userId, string $title, array $definition): array {
		$form = $this->create($userId, $title, false);
		try {
			return $this->saveDraft($userId, $form->getId(), $definition, $form->getRevision());
		} catch (ValidationException $e) {
			// Nothing half-made is left behind for a file that is refused.
			$this->forms->delete($form);
			throw $e;
		}
	}

	/**
	 * Store a new draft. Drafts may be incomplete, so structural problems are
	 * returned as warnings and only publishing enforces validity. A few things
	 * are refused outright because they would corrupt stored data: oversize
	 * documents, a missing title, and reusing the id of a deleted field.
	 *
	 * @param array<string, mixed> $definition
	 * @return array{form: Form, errors: list<array{code: string, path: string}>}
	 * @throws NotFoundException
	 * @param int $baseRevision the revision the editor's copy was loaded from or last saved at; a save over
	 *                          any other revision is refused (docs/SCHEMA.md section 22.6)
	 * @throws ValidationException
	 * @throws DraftConflictException
	 */
	public function saveDraft(string $userId, int $id, array $definition, int $baseRevision): array {
		$form = $this->get($userId, $id, Role::EDITOR);
		if ($form->getRevision() !== $baseRevision) {
			throw $this->conflict($form);
		}
		if ($form->getOwnerId() !== $userId) {
			// Places in the owner's Files and Tables run with the owner's access, so only the owner may change them
			// (docs/SCHEMA.md section 22.5). The whole save is refused, so nothing half of it is stored.
			$moved = Destinations::changes($form->getDraftDefinition(), $definition);
			if ($moved !== []) {
				throw new ValidationException(array_map(static fn (string $path): array => ['code' => 'owner_only_destination', 'path' => $path], $moved));
			}
		}

		$encoded = $this->encode(JsonShape::definition($definition));
		if (strlen($encoded) > self::MAX_DEFINITION_BYTES) {
			throw new ValidationException([['code' => 'too_large', 'path' => '']]);
		}
		$title = $definition['title'] ?? null;
		if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 255) {
			throw new ValidationException([['code' => 'title_invalid', 'path' => 'title']]);
		}
		$fields = $definition['fields'] ?? null;
		if (!is_array($fields) || ($fields !== [] && array_is_list($fields))) {
			throw new ValidationException([['code' => 'fields_invalid', 'path' => 'fields']]);
		}

		// Field ids are never reused: removing a field retires its id.
		$retired = $form->getRetiredIdList();
		$errors = [];
		foreach (array_keys($fields) as $fieldId) {
			if (in_array((string)$fieldId, $retired, true)) {
				$errors[] = ['code' => 'field_id_retired', 'path' => 'fields.' . $fieldId];
			}
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		$retired = RetiredIds::after(
			$retired,
			array_map('strval', array_keys($form->getDraftDefinition()['fields'] ?? [])),
			array_map('strval', array_keys($fields)),
			$this->versions->publishedFieldIds($form->getId()),
		);

		$form->setTitle(trim($title));
		$description = $definition['description'] ?? null;
		$form->setDescription(is_string($description) ? $description : null);
		$form->setDraft($encoded);
		$form->setRetiredIds($this->encode($retired));
		$form->setUpdatedAt($this->time->getTime());
		if (!$this->forms->updateDraftAt($form, $baseRevision, $userId)) {
			// Someone saved between the check above and this write.
			throw $this->conflict($this->forms->find($id));
		}

		return ['form' => $form, 'errors' => array_merge($this->validator->validate($definition), $this->uploadPermissionErrors($form, $definition), $this->imageErrors($form, $definition), $this->responseFileErrors($form, $definition), $this->policy->actionErrors($definition))];
	}

	/**
	 * What in this form reaches into Files or Tables that `$ownerId` may not use: the draft and the published
	 * version, with every check run as that person (docs/SCHEMA.md section 22.7). Used before a form changes
	 * hands, so nothing here changes the form. Not tied to a role: callers decide who may ask.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function destinationErrorsFor(Form $form, string $ownerId): array {
		$asOwner = clone $form;
		$asOwner->setOwnerId($ownerId);
		$definitions = [Destinations::withoutUnfinished($form->getDraftDefinition())];
		$latest = $this->versions->findLatest($form->getId());
		if ($latest !== null) {
			$definitions[] = Destinations::withoutUnfinished($latest->getDefinitionArray());
		}
		$errors = [];
		foreach ($definitions as $definition) {
			foreach (array_merge($this->uploadPermissionErrors($asOwner, $definition), $this->imageErrors($asOwner, $definition), $this->responseFileErrors($asOwner, $definition), $this->tablesErrors($asOwner, $definition), $this->deckErrors($asOwner, $definition)) as $error) {
				$errors[$error['code'] . '|' . $error['path']] = $error;
			}
		}
		return array_values($errors);
	}

	/**
	 * Whether any response holds a file kept in the owner's Files, which would stay behind with them if the
	 * form changed hands (docs/SCHEMA.md section 22.7).
	 */
	public function holdsFilesInFiles(Form $form): bool {
		$definitions = [];
		for ($offset = 0; ; $offset += 200) {
			$page = $this->entries->findByForm($form->getId(), 200, $offset);
			foreach ($page as $entry) {
				$definitions[$entry->getVersionId()] ??= self::fieldsOf($this->versions->find($entry->getVersionId())->getDefinitionArray());
				foreach (UploadService::storedFiles($definitions[$entry->getVersionId()], $entry->getDataArray()) as $file) {
					if ($file['storage'] === UploadPolicy::STORAGE_FILES) {
						return true;
					}
				}
			}
			if (count($page) < 200) {
				return false;
			}
		}
	}

	private function conflict(Form $stored): DraftConflictException {
		$by = $stored->getDraftSavedBy();
		return new DraftConflictException($stored, $by === null ? '' : $this->access->displayName($by));
	}

	/**
	 * Validate the draft strictly and store it as the next immutable version.
	 * Publishing an unchanged draft does not create a duplicate version.
	 *
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function publish(string $userId, int $id): Form {
		$form = $this->get($userId, $id, Role::EDITOR);
		$this->refuseIfArchived($form);
		$draft = $form->getDraftDefinition();

		$errors = array_merge($this->validator->validate($draft), $this->uploadPermissionErrors($form, $draft), $this->imageErrors($form, $draft), $this->responseFileErrors($form, $draft), $this->tablesErrors($form, $draft), $this->deckErrors($form, $draft), $this->policy->actionErrors($draft));
		if ($errors !== []) {
			throw new ValidationException($errors);
		}

		$encoded = $this->encode(JsonShape::definition($draft));
		$latest = $this->versions->findLatest($form->getId());
		$newVersion = false;
		if ($latest === null || $this->canonical($latest->getDefinition()) !== $this->canonical($encoded)) {
			$newVersion = true;
			$version = new Version();
			$version->setFormId($form->getId());
			$version->setVersionNumber(($latest?->getVersionNumber() ?? 0) + 1);
			$version->setSchemaVersion(DefinitionValidator::SCHEMA_VERSION);
			$version->setDefinition($encoded);
			$version->setCreatedAt($this->time->getTime());
			$version->setPublishedBy($userId);
			$latest = $this->versions->insert($version);
		}

		$form->setLatestVersionId($latest->getId());
		$form->setStatus(Form::STATUS_PUBLISHED);
		// Every destination was just checked for the owner, so the form may take responses again.
		$form->setDestinationsPending(0);
		if ($form->getPublicToken() === null) {
			// 36^32 possibilities, so the link cannot be guessed.
			$form->setPublicToken($this->random->generate(32, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS));
		}
		$form->setUpdatedAt($this->time->getTime());
		$form = $this->forms->update($form);
		$this->events->publish(static fn (): FormPublishedEvent => new FormPublishedEvent(EventPayload::formPublished(
			$form->getId(),
			$form->getTitle(),
			$form->getOwnerId(),
			$latest->getId(),
			$latest->getVersionNumber(),
			$newVersion,
			$form->getPublicToken(),
		)));
		return $form;
	}

	/**
	 * Change how a form is shared (docs/SCHEMA.md section 18): its custom address and whether other
	 * websites may frame it. These belong to the form, so they take effect at once, without publishing.
	 *
	 * @param string|null $slug the custom address, or null (or empty) for none
	 * @param array<mixed> $embedOrigins origins allowed to frame the form; empty means any site
	 * @param string|null $password a new password for the link; null (or empty) leaves it as it is
	 * @param bool $removePassword take the password off, unless a new one is given
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function setShare(string $userId, int $id, ?string $slug, bool $embed, array $embedOrigins, ?string $password = null, bool $removePassword = false): Form {
		$form = $this->get($userId, $id, Role::EDITOR);
		$slug = $slug === null ? null : strtolower(trim($slug));
		if ($slug === '') {
			$slug = null;
		}
		$errors = [];
		if ($slug !== null && $slug !== $form->getSlug()) {
			$code = ShareSettings::slugError($slug);
			if ($code === null && $this->forms->addressTaken($slug, $form->getId())) {
				$code = 'slug_taken';
			}
			if ($code !== null) {
				$errors[] = ['code' => $code, 'path' => 'slug'];
			}
		}
		$origins = ShareSettings::normalizeOrigins($embedOrigins);
		if ($origins === null) {
			$errors[] = ['code' => 'embed_origins_invalid', 'path' => 'embedOrigins'];
		}
		$newPassword = $password === null || $password === '' ? null : $password;
		if ($newPassword !== null) {
			$length = mb_strlen($newPassword);
			if ($length < self::MIN_LINK_PASSWORD) {
				$errors[] = ['code' => 'password_too_short', 'path' => 'password'];
			} elseif ($length > self::MAX_LINK_PASSWORD) {
				$errors[] = ['code' => 'password_too_long', 'path' => 'password'];
			}
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}

		if ($newPassword !== null) {
			// Setting a new one also ends every session opened with the old one: the token covers the hash.
			$form->setLinkPassword($this->hasher->hash($newPassword));
		} elseif ($removePassword) {
			$form->setLinkPassword(null);
		}
		$form->setSlug($slug);
		$form->setEmbed($embed ? 1 : 0);
		$form->setEmbedOrigins($origins === [] ? null : $this->encode($origins));
		$form->setUpdatedAt($this->time->getTime());
		try {
			return $this->forms->update($form);
		} catch (\OCP\DB\Exception $e) {
			// Two people asked for the same address at the same moment, and the other one got it.
			if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException([['code' => 'slug_taken', 'path' => 'slug']]);
			}
			throw $e;
		}
	}

	/**
	 * Unpublish (0), reopen (1), or close (2) a form. Reopening needs at least
	 * one published version.
	 *
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function setStatus(string $userId, int $id, int $status): Form {
		$form = $this->get($userId, $id, Role::EDITOR);
		$this->refuseIfArchived($form);
		if (!in_array($status, [Form::STATUS_UNPUBLISHED, Form::STATUS_PUBLISHED, Form::STATUS_CLOSED], true)) {
			throw new ValidationException([['code' => 'status_invalid', 'path' => 'status']]);
		}
		if ($status !== Form::STATUS_UNPUBLISHED && $form->getLatestVersionId() === null) {
			throw new ValidationException([['code' => 'not_published_yet', 'path' => 'status']]);
		}
		if ($status === Form::STATUS_PUBLISHED && $form->needsDestinations()) {
			// Its places in the owner's Files and Tables were never checked for this owner: publishing does it.
			throw new ValidationException([['code' => 'destinations_pending', 'path' => 'status']]);
		}
		$previous = $form->getStatus();
		$form->setStatus($status);
		$form->setUpdatedAt($this->time->getTime());
		$form = $this->forms->update($form);
		if ($previous !== $status) {
			$this->events->publish(static fn (): FormStatusChangedEvent => new FormStatusChangedEvent(EventPayload::formStatusChanged(
				$form->getId(),
				$form->getTitle(),
				$form->getOwnerId(),
				$status,
				$previous,
			)));
		}
		return $form;
	}

	/**
	 * @throws ValidationException
	 */
	private function refuseIfArchived(Form $form): void {
		if ($form->isArchived()) {
			throw new ValidationException([['code' => 'form_archived']]);
		}
	}

	/**
	 * Archive a form or bring it back. An archived form stops taking responses (its public page says
	 * it is closed) but keeps its status, responses and link, so restoring it changes nothing else.
	 *
	 * @throws NotFoundException
	 */
	public function setArchived(string $userId, int $id, bool $archived): Form {
		$form = $this->get($userId, $id, Role::EDITOR);
		if ($form->isArchived() === $archived) {
			return $form;
		}
		$form->setArchivedAt($archived ? $this->time->getTime() : null);
		$form->setUpdatedAt($this->time->getTime());
		return $this->forms->update($form);
	}

	/**
	 * Deletes the form with its versions, entries and action log. There are no
	 * database foreign keys, so this is the only cascade.
	 *
	 * @throws NotFoundException
	 */
	public function delete(string $userId, int $id): void {
		$form = $this->get($userId, $id, Role::OWNER);
		$this->deleteUploadedFiles($form);
		$this->entries->deleteByForm($form->getId());
		$this->actionLog->deleteByForm($form->getId());
		$this->secrets->deleteForForm($form->getId());
		$this->versions->deleteByForm($form->getId());
		$this->shares->deleteByForm($form->getId());
		$this->seen->deleteByForm($form->getId());
		$this->folderForms->deleteByForm($form->getId());
		$this->pins->deleteByForm($form->getId());
		$this->forms->delete($form);
	}

	/**
	 * @return array{total: int, entries: list<array<string, mixed>>, versions: array<int, array<string, mixed>>}
	 *   `versions` holds the definitions the listed entries were submitted against.
	 * @throws NotFoundException
	 */
	public function listEntries(string $userId, int $id, int $limit, int $offset, ?EntryFilter $filter = null): array {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$reading = $this->readsOnly($userId, $form);
		$limit = max(1, min($limit, self::MAX_PAGE_SIZE));
		$offset = max(0, $offset);

		$filter ??= new EntryFilter();
		$found = $this->query->page($form->getId(), $filter, $limit, $offset);
		$result = [];
		$versionDefinitions = [];
		foreach ($found['entries'] as $entry) {
			$result[] = self::entryArray($entry);
			if (!isset($versionDefinitions[$entry->getVersionId()])) {
				$version = $this->versions->find($entry->getVersionId());
				$versionDefinitions[$entry->getVersionId()] = self::shown($version->getDefinitionArray(), $reading);
			}
		}

		return [
			// How many match the filter. Without one it is every response.
			'total' => $found['total'],
			// How many the form has in all, for "12 of 340".
			'grandTotal' => $filter->isActive() ? $this->entries->countByForm($form->getId()) : $found['total'],
			// True when a text or answer search stopped early, so `total` is a lower bound.
			'truncated' => $found['truncated'],
			'entries' => $result,
			'versions' => $versionDefinitions,
		];
	}

	/** Whether this person may only read responses, and so gets the reading copy of a definition (section 22.1). */
	private function readsOnly(string $userId, Form $form): bool {
		return $this->access->role($userId, $form) === Role::REVIEWER;
	}

	/**
	 * @param array<string, mixed> $definition
	 * @return array<mixed>|\stdClass
	 */
	private static function shown(array $definition, bool $readingCopy): array|\stdClass {
		return JsonShape::definition($readingCopy ? ReadingCopy::of($definition) : $definition);
	}

	/**
	 * A response as the owner's app reads it.
	 *
	 * @return array<string, mixed>
	 */
	private static function entryArray(Entry $entry): array {
		return [
			'id' => $entry->getId(),
			'versionId' => $entry->getVersionId(),
			'userId' => $entry->getUserId(),
			'submittedAt' => $entry->getSubmittedAt(),
			'status' => $entry->getStatus(),
			'note' => $entry->getNote(),
			'waitlisted' => $entry->isWaitlisted(),
			'data' => JsonShape::map($entry->getDataArray()),
		];
	}

	/**
	 * One response with the definition it answered and its neighbours by time, for a page of its own
	 * (docs/SCHEMA.md section 20.4).
	 *
	 * @return array{entry: array<string, mixed>, version: array<mixed>|\stdClass, previousId: int|null, nextId: int|null}
	 * @throws NotFoundException
	 */
	public function getEntry(string $userId, int $id, int $entryId): array {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$entry = $this->entries->findInForm($form->getId(), $entryId);
		$neighbours = $this->entries->neighbours($entry);
		return [
			'entry' => self::entryArray($entry),
			'version' => self::shown($this->versions->find($entry->getVersionId())->getDefinitionArray(), $this->readsOnly($userId, $form)),
			'previousId' => $neighbours['previous'],
			'nextId' => $neighbours['next'],
		];
	}

	/**
	 * The owner opened the list of responses (docs/SCHEMA.md section 20.1): from now on only later
	 * responses are new. Answers the moment before, so the list can still mark what was new on this visit.
	 *
	 * @throws NotFoundException
	 */
	public function markResponsesSeen(string $userId, int $id): ?int {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$previous = $this->seen->get($form->getId(), $userId);
		$this->seen->set($form->getId(), $userId, $this->time->getTime());
		return $previous;
	}

	/**
	 * Give a response one of the administrator's statuses, or none (docs/SCHEMA.md section 20.2).
	 *
	 * @return array<string, mixed> the response
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function setEntryStatus(string $userId, int $id, int $entryId, ?string $status): array {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$this->requireStatus($status);
		$entry = $this->entries->findInForm($form->getId(), $entryId);
		$this->changeStatus($form, $entry, $status, $userId);
		return self::entryArray($entry);
	}

	/**
	 * Give several responses a status: the ones with these ids, or every response a filter matches, with
	 * the rules of a bulk delete (docs/SCHEMA.md section 17.1).
	 *
	 * @param list<int>|null $ids
	 * @return int how many changed
	 * @throws NotFoundException
	 * @throws ValidationException
	 * @throws \OCA\Webforms\Exception\CountChangedException
	 */
	public function setEntriesStatus(string $userId, int $id, ?string $status, ?array $ids, EntryFilter $filter, int $expected): int {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$this->requireStatus($status);
		$changed = 0;
		foreach ($this->selectEntries($form, $ids, $filter, $expected) as $entry) {
			if ($this->changeStatus($form, $entry, $status, $userId)) {
				$changed++;
			}
		}
		return $changed;
	}

	/**
	 * The owner's private note on a response (docs/SCHEMA.md section 20.3). Empty text removes it.
	 *
	 * @return array<string, mixed> the response
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function setEntryNote(string $userId, int $id, int $entryId, string $note): array {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$note = trim(str_replace(["\r\n", "\r"], "\n", $note));
		if (mb_strlen($note) > self::MAX_NOTE) {
			throw new ValidationException([['code' => 'note_too_long', 'path' => 'note']]);
		}
		$entry = $this->entries->findInForm($form->getId(), $entryId);
		$entry->setNote($note === '' ? null : $note);
		$this->entries->update($entry);
		return self::entryArray($entry);
	}

	/**
	 * @throws ValidationException
	 */
	private function requireStatus(?string $status): void {
		if ($status !== null && !$this->statuses->has($status)) {
			throw new ValidationException([['code' => 'status_invalid', 'path' => 'status']]);
		}
	}

	/**
	 * @return bool false when the response already had that status, and then nothing happens
	 */
	private function changeStatus(Form $form, Entry $entry, ?string $status, string $changedBy): bool {
		$previous = $entry->getStatus();
		if ($previous === $status) {
			return false;
		}
		$entry->setStatus($status);
		$this->entries->update($entry);
		$this->events->publish(static fn (): EntryStatusChangedEvent => new EntryStatusChangedEvent(EventPayload::entryStatusChanged(
			$form->getId(),
			$form->getTitle(),
			$form->getOwnerId(),
			$entry->getVersionId(),
			$entry->getId(),
			$status,
			$previous,
			$changedBy,
		)));
		return true;
	}

	/**
	 * The responses a bulk change is about: the ones with these ids, or everything a filter matches when
	 * that is still the number the person confirmed.
	 *
	 * @param list<int>|null $ids
	 * @return list<Entry>
	 * @throws ValidationException
	 * @throws \OCA\Webforms\Exception\CountChangedException
	 */
	private function selectEntries(Form $form, ?array $ids, EntryFilter $filter, int $expected): array {
		if ($ids !== null) {
			if (count($ids) > self::MAX_BULK_IDS) {
				throw new ValidationException([['code' => 'too_many_selected', 'path' => 'ids']]);
			}
			return $this->query->byIds($form->getId(), $ids);
		}
		$found = $this->query->all($form->getId(), $filter, self::MAX_BULK_MATCHES);
		if ($found['truncated']) {
			// Too many for one go: narrow the filter, or for a delete let retention do it.
			throw new ValidationException([['code' => 'too_many_matches', 'path' => 'filter']]);
		}
		if (count($found['entries']) !== $expected) {
			throw new \OCA\Webforms\Exception\CountChangedException(count($found['entries']));
		}
		return $found['entries'];
	}

	/**
	 * What the matching responses add up to (docs/SCHEMA.md section 17.2).
	 *
	 * @return array<string, mixed>
	 * @throws NotFoundException
	 */
	public function summarizeEntries(string $userId, int $id, EntryFilter $filter): array {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$summary = new EntrySummary();
		/** @var array<int, array{order: list<string>, fields: array<string, array<string, mixed>>}> $versions */
		$versions = [];
		$truncated = $this->query->each($form->getId(), $filter, function (Entry $entry) use ($summary, &$versions): void {
			$versionId = $entry->getVersionId();
			if (!isset($versions[$versionId])) {
				$definition = $this->versions->find($versionId)->getDefinitionArray();
				$versions[$versionId] = ['order' => CsvExporter::layoutOrder($definition), 'fields' => self::fieldsOf($definition)];
			}
			$summary->add($versionId, $versions[$versionId]['order'], $versions[$versionId]['fields'], $entry->getDataArray(), $entry->getSubmittedAt());
		});
		return $summary->result() + ['truncated' => $truncated];
	}

	/**
	 * @throws NotFoundException
	 */
	public function deleteEntry(string $userId, int $id, int $entryId): void {
		$form = $this->get($userId, $id, Role::EDITOR);
		$this->removeEntry($form, $this->entries->findInForm($form->getId(), $entryId), $userId);
	}

	/**
	 * Delete several responses (docs/SCHEMA.md section 17.1): the ones with these ids, or every response a
	 * filter matches. A filter needs `$expected`, the number the person confirmed, and nothing is deleted
	 * if it no longer matches that many.
	 *
	 * @param list<int>|null $ids
	 * @return int how many were deleted
	 * @throws NotFoundException
	 * @throws ValidationException
	 * @throws \OCA\Webforms\Exception\CountChangedException
	 */
	public function deleteEntries(string $userId, int $id, ?array $ids, EntryFilter $filter, int $expected): int {
		$form = $this->get($userId, $id, Role::EDITOR);
		$entries = $this->selectEntries($form, $ids, $filter, $expected);
		foreach ($entries as $entry) {
			$this->removeEntry($form, $entry, $userId);
		}
		return count($entries);
	}

	/**
	 * Everything that goes with one response: its uploaded files, its delivery log, and the response itself,
	 * then the event for Flow.
	 */
	private function removeEntry(Form $form, Entry $entry, string $deletedBy): void {
		$definition = $this->versions->find($entry->getVersionId())->getDefinitionArray();
		$this->uploads->deleteFilesOf($form->getOwnerId(), self::fieldsOf($definition), $entry->getDataArray());
		// Its deliveries go with it, so the log never points at a response that no longer exists.
		$this->actionLog->deleteByEntry($entry->getId());
		$this->entries->delete($entry);
		$this->events->publish(static fn (): EntryDeletedEvent => new EntryDeletedEvent(EventPayload::entryDeleted(
			$form->getId(),
			$form->getTitle(),
			$form->getOwnerId(),
			$entry->getVersionId(),
			$entry->getId(),
			$deletedBy,
		)));
	}

	/**
	 * One file of a response, for the owner to download.
	 *
	 * @return array{name: string, size: int, mime: string, stream: resource}
	 * @throws NotFoundException
	 */
	public function openEntryFile(string $userId, int $id, int $entryId, string $fieldId, int $index): array {
		$form = $this->get($userId, $id, Role::REVIEWER);
		$entry = $this->entries->findInForm($form->getId(), $entryId);
		$fields = self::fieldsOf($this->versions->find($entry->getVersionId())->getDefinitionArray());
		$data = $entry->getDataArray();
		$files = UploadService::storedFiles(isset($fields[$fieldId]) ? [$fieldId => $fields[$fieldId]] : [], isset($data[$fieldId]) ? [$fieldId => $data[$fieldId]] : []);
		if (!isset($files[$index])) {
			throw new NotFoundException();
		}
		$opened = $this->uploads->open($form->getOwnerId(), $files[$index]);
		if ($opened === null) {
			throw new NotFoundException();
		}
		return $opened;
	}

	/**
	 * Upload fields whose destination the owner may not use. The folder is checked against the owner's
	 * own permissions, so a form cannot send files anywhere its owner could not put them.
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array{code: string, path: string}>
	 */
	private function uploadPermissionErrors(Form $form, array $definition): array {
		$title = is_string($definition['title'] ?? null) ? $definition['title'] : $form->getTitle();
		$errors = [];
		foreach (self::fieldsOf($definition) as $fieldId => $field) {
			if (($field['type'] ?? null) !== FieldType::FILE || UploadPolicy::storage($field) !== UploadPolicy::STORAGE_FILES) {
				continue;
			}
			try {
				$this->uploads->requireDestination($form->getOwnerId(), $title, $field, (string)$fieldId);
			} catch (UploadRejected $e) {
				$errors[] = ['code' => $e->reason, 'path' => 'fields.' . $fieldId];
			}
		}
		return $errors;
	}

	/**
	 * Image blocks whose picture is not in the owner's Files, or is too large to serve
	 * (docs/SCHEMA.md section 4.9). A picture that goes missing later simply stops showing.
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array{code: string, path: string}>
	 */
	private function imageErrors(Form $form, array $definition): array {
		$errors = [];
		foreach (self::fieldsOf($definition) as $fieldId => $field) {
			$src = ($field['type'] ?? null) === FieldType::IMAGE ? ($field['src'] ?? null) : null;
			if (!is_string($src) || ImageSource::kind($src) !== ImageSource::FILES) {
				continue;
			}
			if (!$this->images->exists($form->getOwnerId(), (string)ImageSource::filesPath($src))) {
				$errors[] = ['code' => 'field_image_missing', 'path' => 'fields.' . $fieldId . '.src'];
			}
		}
		return $errors;
	}

	/**
	 * `files` actions whose CSV file the owner may not change or create (docs/SCHEMA.md section 19).
	 * Checked when the draft is saved (as a warning), at publish, and again on every run.
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array{code: string, path: string}>
	 */
	private function responseFileErrors(Form $form, array $definition): array {
		$errors = [];
		foreach (is_array($definition['actions'] ?? null) ? $definition['actions'] : [] as $index => $action) {
			if (!is_array($action) || ($action['type'] ?? null) !== 'files' || !is_string($action['path'] ?? null)) {
				continue;
			}
			$path = CsvFile::cleanPath($action['path']);
			if ($path !== null && !$this->responseFiles->canWrite($form->getOwnerId(), $path)) {
				$errors[] = ['code' => 'files_not_writable', 'path' => 'actions[' . $index . '].path'];
			}
		}
		return $errors;
	}

	/**
	 * What only Tables can tell: the table exists, the owner may add rows to it, and each mapped column
	 * can take its source. Checked at publish and again on every run (docs/SCHEMA.md section 15).
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array<string, mixed>>
	 */
	private function tablesErrors(Form $form, array $definition): array {
		$fields = self::fieldsOf($definition);
		$errors = [];
		$writable = null;
		foreach (is_array($definition['actions'] ?? null) ? $definition['actions'] : [] as $index => $action) {
			if (!is_array($action) || ($action['type'] ?? null) !== 'tables' || !is_int($action['tableId'] ?? null) || !is_array($action['map'] ?? null)) {
				continue;
			}
			$path = 'actions[' . $index . ']';
			if (!$this->tables->isAvailable()) {
				$errors[] = ['code' => 'tables_unavailable', 'path' => $path];
				continue;
			}
			try {
				$writable ??= array_column($this->tables->writableTables($form->getOwnerId()), 'id');
				if (!in_array($action['tableId'], $writable, true)) {
					$errors[] = ['code' => 'tables_not_allowed', 'path' => $path . '.tableId'];
					continue;
				}
				$columns = [];
				foreach ($this->tables->columns($action['tableId'], $form->getOwnerId()) as $column) {
					$columns[(int)$column['id']] = $column;
				}
			} catch (TablesFailure $e) {
				$errors[] = ['code' => $e->reason, 'path' => $path . '.tableId'];
				continue;
			}
			foreach ($action['map'] as $columnId => $source) {
				$column = $columns[(int)$columnId] ?? null;
				if ($column === null) {
					$errors[] = ['code' => 'tables_column_missing', 'path' => $path . '.map.' . $columnId];
					continue;
				}
				$sourceType = is_string($source) && in_array($source, TablesValue::META, true) ? $source : (is_array($fields[$source] ?? null) ? FieldType::valueType($fields[$source]) : '');
				if (!TablesValue::compatible($sourceType, $column)) {
					$errors[] = ['code' => 'tables_type_mismatch', 'path' => $path . '.map.' . $columnId];
				}
			}
		}
		return $errors;
	}

	/**
	 * What only Deck can tell: the board exists and is not archived, the owner may edit it, the list belongs to
	 * it and each label exists. Checked at publish and again on every run (docs/SCHEMA.md section 25).
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array<string, mixed>>
	 */
	private function deckErrors(Form $form, array $definition): array {
		$errors = [];
		foreach (is_array($definition['actions'] ?? null) ? $definition['actions'] : [] as $index => $action) {
			if (!is_array($action) || ($action['type'] ?? null) !== 'deck' || !is_int($action['boardId'] ?? null) || !is_int($action['stackId'] ?? null)) {
				continue;
			}
			$path = 'actions[' . $index . ']';
			if (!$this->deck->isAvailable()) {
				$errors[] = ['code' => 'deck_unavailable', 'path' => $path];
				continue;
			}
			try {
				$board = $this->deck->board($action['boardId'], $form->getOwnerId());
			} catch (DeckFailure $e) {
				// A board the owner cannot reach and one that is gone look the same, as Deck itself does.
				$errors[] = ['code' => match ($e->reason) {
					'deck_forbidden' => 'deck_not_allowed',
					'deck_not_found' => 'deck_board_missing',
					default => $e->reason,
				}, 'path' => $path . '.boardId'];
				continue;
			}
			if (!in_array($action['stackId'], array_column($board['stacks'], 'id'), true)) {
				$errors[] = ['code' => 'deck_bad_stack', 'path' => $path . '.stackId'];
			}
			$known = array_column($board['labels'], 'id');
			foreach (is_array($action['labels'] ?? null) ? $action['labels'] : [] as $i => $label) {
				if (!in_array($label, $known, true)) {
					$errors[] = ['code' => 'deck_label_missing', 'path' => $path . '.labels[' . $i . ']'];
				}
			}
		}
		return $errors;
	}

	/** Removes the uploaded files of every response, and uploads still waiting, when a form is deleted. */
	private function deleteUploadedFiles(Form $form): void {
		$definitions = [];
		for ($offset = 0; ; $offset += 200) {
			$page = $this->entries->findByForm($form->getId(), 200, $offset);
			foreach ($page as $entry) {
				$definitions[$entry->getVersionId()] ??= self::fieldsOf($this->versions->find($entry->getVersionId())->getDefinitionArray());
				$this->uploads->deleteFilesOf($form->getOwnerId(), $definitions[$entry->getVersionId()], $entry->getDataArray());
			}
			if (count($page) < 200) {
				break;
			}
		}
		$this->uploads->discardPending($form->getId());
	}

	/**
	 * @param array<string, mixed> $definition
	 * @return array<string, array<string, mixed>>
	 */
	private static function fieldsOf(array $definition): array {
		$fields = $definition['fields'] ?? [];
		return is_array($fields) ? array_filter($fields, 'is_array') : [];
	}

	/**
	 * One form as this person sees it. A Reviewer gets no draft and nothing about the link, because they
	 * may only read responses (docs/SCHEMA.md section 22.1).
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(Form $form, string $userId, bool $withDraft = false): array {
		$role = $this->access->role($userId, $form) ?? Role::REVIEWER;
		$latestId = $form->getLatestVersionId();
		$latest = $latestId === null ? null : ($this->versions->findByIds([$latestId])[$latestId] ?? null);
		$seenAt = $this->seen->get($form->getId(), $userId);
		$data = $this->describe(
			$form,
			$latest,
			$this->entries->countByForm($form->getId()),
			$this->entries->countWaitlisted($form->getId()),
			$this->entries->countNew($form->getId(), $seenAt),
			$role,
			$role !== Role::OWNER && $this->shares->findOne($form->getId(), FormShare::TYPE_USER, $userId) !== null,
			$seenAt,
			$this->access->displayName($form->getOwnerId()),
		);
		if ($withDraft && $role->atLeast(Role::EDITOR)) {
			$data['draft'] = JsonShape::definition($form->getDraftDefinition());
			$data['hasUnpublishedChanges'] = $latest === null ? true : $this->differs($form, $latest);
			// Ids that cannot be used again, so the builder can say so before the server has to refuse.
			$data['retiredIds'] = $form->getRetiredIdList();
		}
		return $data;
	}

	/**
	 * A form as the person sees it. `availability` says whether the published form takes responses by
	 * its own limit and dates and the server's cap (docs/SCHEMA.md section 3.1); it is null until the
	 * form has been published. A closed or archived form takes none whatever it says. `responses` is
	 * all the form has, and `$waitlisted` of them are on its waiting list (section 3.2).
	 *
	 * @param bool $direct a share was made with their own account, so they may leave the form
	 * @return array<string, mixed>
	 */
	private function describe(Form $form, ?Version $latest, int $responses, int $waitlisted, int $newResponses, Role $role, bool $direct, ?int $seenAt, string $ownerName): array {
		$availability = null;
		if ($latest !== null) {
			$settings = $latest->getDefinitionArray()['settings'] ?? [];
			$availability = Availability::of(
				is_array($settings) ? $settings : [],
				$this->time->getTime(),
				$responses - $waitlisted,
				$this->policy->settings()->maxResponsesPerForm(),
				$responses,
			);
			$availability['waitlisted'] = $waitlisted;
			$availability['waitsWhenFull'] = Availability::waitsWhenFull(is_array($settings) ? $settings : []);
		}
		$data = [
			'id' => $form->getId(),
			'title' => $form->getTitle(),
			'description' => $form->getDescription(),
			'status' => $form->getStatus(),
			'role' => $role->key(),
			'ownerId' => $form->getOwnerId(),
			'ownerName' => $ownerName,
			// Only a share made with their own account can be left; one through a group is the group's.
			'canLeave' => $direct,
			'publicToken' => $form->getPublicToken(),
			'slug' => $form->getSlug(),
			// Never the password or its hash, only whether there is one.
			'hasPassword' => $form->hasLinkPassword(),
			'embed' => $form->isEmbeddable(),
			'embedOrigins' => $form->getEmbedOriginList(),
			'latestVersionId' => $form->getLatestVersionId(),
			'archivedAt' => $form->getArchivedAt(),
			'createdAt' => $form->getCreatedAt(),
			'updatedAt' => $form->getUpdatedAt(),
			'revision' => $form->getRevision(),
			'destinationsPending' => $form->needsDestinations(),
			'availability' => $availability,
			// Responses that arrived since this person last opened the list (docs/SCHEMA.md sections 20.1 and 22.4).
			'newCount' => $newResponses,
			'responsesSeenAt' => $seenAt,
		];
		if (!$role->atLeast(Role::EDITOR)) {
			// How the form is shared is for those who may edit it. Where it is (its link and custom address) is
			// public by design, so every role sees it, read only (docs/SCHEMA.md section 22.1).
			unset($data['hasPassword'], $data['embed'], $data['embedOrigins']);
		}
		return $data;
	}

	private function differs(Form $form, Version $latest): bool {
		$draft = $this->encode(JsonShape::definition($form->getDraftDefinition()));
		return $this->canonical($latest->getDefinition()) !== $this->canonical($draft);
	}

	/**
	 * @param array<mixed>|\stdClass $value
	 */
	private function encode(array|\stdClass $value): string {
		return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/**
	 * Re-encode so that formatting differences do not count as changes.
	 */
	private function canonical(string $json): string {
		return $this->encode(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
	}
}
