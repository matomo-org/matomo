<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Plugin;

use Piwik\Plugin\UserPreferencesProvider;
use Piwik\Plugins\ExampleSettingsPlugin\UserPreferences\CollapsedSections;
use Piwik\Plugins\UsersManager\UserPreferences\DefaultReportDate;
use Piwik\Settings\FieldConfig;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group UserPreferencesProvider
 */
class UserPreferencesProviderTest extends IntegrationTestCase
{
    public function testGetPreferenceFindsCorePreference(): void
    {
        $preference = (new UserPreferencesProvider())->getPreference('defaultReportDate');

        self::assertInstanceOf(DefaultReportDate::class, $preference);
        self::assertSame(FieldConfig::TYPE_STRING, $preference->getType());
        self::assertFalse($preference->isValidValue(['today']));
    }

    public function testGetPreferenceFindsPreferenceOfAnotherPlugin(): void
    {
        $preference = (new UserPreferencesProvider())->getPreference('exampleCollapsedSections');

        self::assertInstanceOf(CollapsedSections::class, $preference);
        self::assertTrue($preference->isValidValue(['visits']));
        self::assertFalse($preference->isValidValue('visits'));
    }

    public function testGetPreferenceAcceptsAnyValueForNameDeclaredInDiEntry(): void
    {
        $preference = (new UserPreferencesProvider())->getPreference('declaredInDiEntry');

        self::assertNotNull($preference);
        self::assertSame('declaredInDiEntry', $preference->getName());
        self::assertNull($preference->getType());
        self::assertTrue($preference->isValidValue(['a' => ['b' => 1]]));
        self::assertFalse($preference->getDefaultValue('anyUser'));
    }

    public function testGetPreferenceKeepsTheClassTypeWhenTheNameIsAlsoDeclaredInDiEntry(): void
    {
        $preference = (new UserPreferencesProvider())->getPreference('hideSegmentDefinitionChangeMessage');

        self::assertNotNull($preference);
        self::assertSame(FieldConfig::TYPE_BOOL, $preference->getType());
    }

    public function testGetPreferenceAcceptsAnyValueForLdapUserFlagUntilLoginLdapDefinesIt(): void
    {
        $provider = new UserPreferencesProvider();
        $preference = $provider->getPreference('isLDAPUser');

        self::assertNotNull($preference);
        self::assertNull($preference->getType());
        self::assertContains('isLDAPUser', $provider->getPreferenceNames());
    }

    public function testGetPreferenceNamesListsClassesAndDiEntryOnce(): void
    {
        $names = (new UserPreferencesProvider())->getPreferenceNames();

        self::assertContains('defaultReportDate', $names);
        self::assertContains('exampleCollapsedSections', $names);
        self::assertContains('declaredInDiEntry', $names);
        self::assertSame(array_values(array_unique($names)), $names);
    }

    public function testGetPreferenceReturnsNullForUnknownName(): void
    {
        self::assertNull((new UserPreferencesProvider())->getPreference('unknownPreference'));
    }

    /**
     * @param mixed $value
     * @dataProvider getValuesByType
     */
    public function testIsValidValueChecksTheType(string $type, $value, bool $expected): void
    {
        $preference = new class ($type) extends \Piwik\Plugin\UserPreference {
            public function __construct(private readonly string $type)
            {
            }

            public function getName(): string
            {
                return 'typed';
            }

            public function getType(): string
            {
                return $this->type;
            }
        };

        self::assertSame($expected, $preference->isValidValue($value));
    }

    /**
     * @return iterable<string, array{string, mixed, bool}>
     */
    public function getValuesByType(): iterable
    {
        yield 'string' => [FieldConfig::TYPE_STRING, 'last7', true];
        yield 'string from int' => [FieldConfig::TYPE_STRING, 5, true];
        yield 'string not from bool' => [FieldConfig::TYPE_STRING, true, false];
        yield 'string not from array' => [FieldConfig::TYPE_STRING, ['last7'], false];
        yield 'string not from null' => [FieldConfig::TYPE_STRING, null, false];
        yield 'int from numeric string' => [FieldConfig::TYPE_INT, '5', true];
        yield 'int not from text' => [FieldConfig::TYPE_INT, 'five', false];
        yield 'bool from 1 string' => [FieldConfig::TYPE_BOOL, '1', true];
        yield 'bool from false' => [FieldConfig::TYPE_BOOL, false, true];
        yield 'bool not from true string' => [FieldConfig::TYPE_BOOL, 'true', false];
        yield 'array' => [FieldConfig::TYPE_ARRAY, [], true];
        yield 'array not from string' => [FieldConfig::TYPE_ARRAY, 'a', false];
        yield 'unknown type' => ['object', 'a', false];
    }

    /**
     * @return array<string, mixed>
     */
    public function provideContainerConfig(): array
    {
        return [
            'usersmanager.user_preference_names' => \Piwik\DI::add(['declaredInDiEntry', 'hideSegmentDefinitionChangeMessage']),
        ];
    }
}
