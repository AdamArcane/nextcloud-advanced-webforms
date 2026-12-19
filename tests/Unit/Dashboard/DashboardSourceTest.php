<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ArcaneX
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Webforms\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;

/**
 * The Dashboard widgets show a form's title and a time, never an answer (docs/SCHEMA.md section 26.1). Their
 * classes need a Nextcloud server to load, so this reads their source.
 */
final class DashboardSourceTest extends TestCase {
	private static function source(string $path): string {
		$source = file_get_contents(__DIR__ . '/../../../lib/' . $path);
		self::assertIsString($source);
		return $source;
	}

	public function testTheServiceNeverReadsAnswersARespondentOrANote(): void {
		$source = self::source('Service/DashboardService.php');
		foreach (['getData', 'getUserId()', 'getNote', 'getStatus()', 'getDraft'] as $forbidden) {
			// Entry::getStatus is the response's status, so it may not be read here. The form's status is read as
			// $form->getStatus(), which is a different call.
			if ($forbidden === 'getStatus()') {
				self::assertStringNotContainsString('$entry->getStatus()', $source);
				continue;
			}
			if ($forbidden === 'getUserId()') {
				self::assertStringNotContainsString('$entry->getUserId()', $source);
				continue;
			}
			self::assertStringNotContainsString($forbidden, $source, 'DashboardService must not read ' . $forbidden);
		}
	}

	public function testTheServiceOnlyReads(): void {
		$source = self::source('Service/DashboardService.php');
		foreach (['->insert(', '->update(', '->delete', '->set(', '->mark', '->save'] as $write) {
			self::assertStringNotContainsString($write, $source, 'DashboardService must not call ' . $write);
		}
	}

	public function testBothListsComeFromTheFormsThePersonCanOpen(): void {
		$source = self::source('Service/DashboardService.php');
		self::assertSame(2, substr_count($source, '$this->access->accessible('), 'Recent responses and Pinned forms each start from FormAccess.');
		self::assertStringNotContainsString('findByOwner', $source);
	}

	public function testTheWidgetsAreNotGivenAnAnswerToShow(): void {
		foreach (['Dashboard/RecentResponsesWidget.php', 'Dashboard/PinnedFormsWidget.php'] as $path) {
			$source = self::source($path);
			self::assertStringNotContainsString('getDataArray', $source);
			self::assertStringNotContainsString('answers', $source);
		}
	}

	public function testAPinHasNoStartingValuesBecauseAnEntityOnlyInsertsWhatChanged(): void {
		// A property that starts as 'responses' and is then set to 'responses' is not marked changed, so it is
		// left out of the INSERT and the column has no default: "Field 'target' doesn't have a default value".
		$source = self::source('Db/Pin.php');
		foreach (['userId', 'formId', 'target', 'position', 'createdAt'] as $property) {
			self::assertMatchesRegularExpression('/protected \$' . $property . ';/', $source, $property . ' must start empty');
		}
	}

	public function testTheFormLinkIsNotAskedOfTheRouterByName(): void {
		// 'webforms.public_page.show' made the router answer the site's front page on a real server, so a click on
		// "Fill in" only reloaded the Dashboard.
		self::assertStringNotContainsString('public_page', self::source('Dashboard/DashboardLinks.php'));
	}

	public function testTheWidgetsDrawTheirOwnRowsBecauseTheDashboardsItemListOpensANewTab(): void {
		// The Dashboard's own item list (WidgetItem) hardcodes target="_blank" on every row, so the rows are drawn
		// by the app's own script and are plain links in the same tab.
		foreach (['Dashboard/RecentResponsesWidget.php', 'Dashboard/PinnedFormsWidget.php'] as $path) {
			$source = self::source($path);
			self::assertStringContainsString("Util::addScript(Application::APP_ID, Application::APP_ID . '-dashboard')", $source);
			self::assertStringContainsString("Util::addStyle(Application::APP_ID, Application::APP_ID . '-dashboard')", $source);
			self::assertStringNotContainsString('WidgetItem', $source);
			self::assertStringNotContainsString('IAPIWidget', $source);
		}
	}

	public function testTheDataRoutesOnlyReadAndAreThePersonsOwn(): void {
		$source = self::source('Controller/DashboardController.php');
		self::assertSame(substr_count($source, "\t#[FrontpageRoute("), substr_count($source, "\t#[NoAdminRequired]"));
		self::assertSame(2, substr_count($source, "#[FrontpageRoute(verb: 'GET'"));
		self::assertStringNotContainsString("verb: 'POST'", $source);
		self::assertStringNotContainsString("verb: 'PUT'", $source);
		self::assertStringNotContainsString("verb: 'DELETE'", $source);
		self::assertStringNotContainsString('PublicPage', $source);
	}

	public function testTheHeaderIconIsTheBlackOneBecauseTheDashboardInvertsItInTheDarkTheme(): void {
		self::assertStringContainsString("'app-black.svg'", self::source('Dashboard/DashboardLinks.php'));
		self::assertStringNotContainsString("'app.svg'", self::source('Dashboard/DashboardLinks.php'));
		$black = file_get_contents(__DIR__ . '/../../../img/app-black.svg');
		self::assertIsString($black);
		self::assertStringContainsString('#000', $black, 'img/app-black.svg is the black icon.');
	}

	public function testTheHeaderIconClassHasAStyleBecauseAScriptWidgetsIconIsAClassNotAnImage(): void {
		$css = file_get_contents(__DIR__ . '/../../../src/dashboard.css');
		self::assertIsString($css);
		self::assertStringContainsString('.icon-webforms', $css);
		self::assertStringContainsString('no-repeat', $css, 'The Dashboard sizes the icon, and a background repeats unless told not to.');
		self::assertStringContainsString('--background-invert-if-dark', $css);
		self::assertStringContainsString("'icon-webforms'", self::source('Dashboard/RecentResponsesWidget.php'));
		self::assertStringContainsString("'icon-webforms'", self::source('Dashboard/PinnedFormsWidget.php'));
	}

	public function testTheWidgetsAreRegistered(): void {
		$source = self::source('AppInfo/Application.php');
		self::assertStringContainsString('registerDashboardWidget(RecentResponsesWidget::class)', $source);
		self::assertStringContainsString('registerDashboardWidget(PinnedFormsWidget::class)', $source);
	}

	public function testEveryPinRouteIsThePersonsOwn(): void {
		$source = self::source('Controller/PinController.php');
		// Count the attribute lines, not the comment that mentions one.
		self::assertSame(substr_count($source, "\t#[FrontpageRoute("), substr_count($source, "\t#[NoAdminRequired]"));
		self::assertStringNotContainsString('PublicAccess', $source);
	}
}
