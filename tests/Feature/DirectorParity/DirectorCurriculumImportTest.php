<?php

namespace Tests\Feature\DirectorParity;

use Tests\Feature\CurriculumImportTest;

/**
 * Reruns {@see CurriculumImportTest} with a Director as the department office account.
 * Directors share the import workflow and can review their department's import settings.
 */
final class DirectorCurriculumImportTest extends CurriculumImportTest
{
    protected string $officeRole = 'director';
}
