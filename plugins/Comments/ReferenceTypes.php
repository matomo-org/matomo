<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Piwik;

/**
 * The reference types registered by the activated plugins.
 */
class ReferenceTypes
{
    private const ID_PATTERN = '/^[a-zA-Z0-9_]{1,50}$/D';
    private const REFERENCE_ID_PATTERN = '/^[a-zA-Z0-9_.:\-]{1,100}$/D';

    /**
     * @var array<string, ReferenceType>|null
     */
    private ?array $types = null;

    /**
     * @return array<string, ReferenceType> by id
     */
    public function all(): array
    {
        if ($this->types === null) {
            $this->types = [];
            foreach ($this->collect() as $type) {
                if ($type instanceof ReferenceType && preg_match(self::ID_PATTERN, $type->getId())) {
                    $this->types[$type->getId()] = $type;
                }
            }
        }

        return $this->types;
    }

    /**
     * @return array<mixed> what the plugins registered
     */
    private function collect(): array
    {
        $types = [];

        /**
         * Lets plugins register the kinds of objects users can comment on. Add an instance of a
         * {@see \Piwik\Plugins\Comments\ReferenceType} subclass per kind of object.
         *
         * **Example**
         *
         *     public function addCommentReferenceTypes(array &$referenceTypes): void
         *     {
         *         $referenceTypes[] = new GoalReferenceType();
         *     }
         *
         * @param \Piwik\Plugins\Comments\ReferenceType[] &$referenceTypes The registered reference types.
         */
        Piwik::postEvent('Comments.addReferenceTypes', [&$types]);

        return $types;
    }

    /**
     * The registered type, after checking the reference id's format.
     *
     * @throws \InvalidArgumentException for an unknown type or a malformed reference id
     */
    public function get(string $referenceType, string $referenceId): ReferenceType
    {
        $types = $this->all();
        if (!isset($types[$referenceType])) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorUnknownReferenceType'));
        }
        if (!preg_match(self::REFERENCE_ID_PATTERN, $referenceId)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidReference'));
        }

        return $types[$referenceType];
    }

    /**
     * Forgets the registered types, so the next call asks the plugins again (tests).
     */
    public function reset(): void
    {
        $this->types = null;
    }
}
