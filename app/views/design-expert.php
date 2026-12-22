<?php
declare(strict_types=1);

use function HybridCms\DesignExpert\groups;
use function HybridCms\DesignExpert\normalize;

// The caller supplies its authenticated HTML form and controls its save route.
$expertValues = normalize($expertPreset);
foreach (array_intersect_key($expertInvalidInput ?? [], $expertValues) as $expertField => $expertAttempt) {
    if (is_string($expertAttempt) && strlen($expertAttempt) <= 64 && $expertField !== 'enabled' && $expertField !== 'advanced') {
        $expertValues[$expertField] = $expertAttempt;
    }
}
foreach (groups() as $expertGroup => [$expertLabel, $expertColors, $expertNumbers, $expertChoices]):
?>
<details class="admin-details admin-design-rubric" id="expert-<?= h($expertGroup) ?>" data-design-rubric<?= ($expertOpenRubrics ?? false) ? ' open' : '' ?>>
<summary><?= h($expertLabel) ?></summary>
<div class="admin-details-body admin-theme-options">
<?php foreach ($expertColors as $expertKey => [$expertFieldLabel]): ?>
<label class="admin-field admin-design-color"><span><?= h($expertFieldLabel) ?></span><input type="color" name="<?= h($expertKey) ?>" value="<?= h($expertValues[$expertKey]) ?>"><span class="admin-design-color-value" data-design-color-value><?= h($expertValues[$expertKey]) ?></span></label>
<?php endforeach; ?>
<?php foreach ($expertNumbers as $expertKey => [$expertFieldLabel, $expertDefault, $expertMin, $expertMax, $expertStep, $expertUnit]): ?>
<label class="admin-field"><span><?= h($expertFieldLabel) ?> (<?= h($expertUnit) ?><?= isset(\HybridCms\DesignExpert\EXTRA_NUMBERS[$expertKey]) ? ', 0 = Standard' : '' ?>)</span><input type="number" name="<?= h($expertKey) ?>" value="<?= h((string) $expertValues[$expertKey]) ?>" min="<?= $expertMin ?>" max="<?= $expertMax ?>" step="<?= $expertStep ?>" required></label>
<?php endforeach; ?>
<?php foreach ($expertChoices as $expertKey => [$expertFieldLabel, $expertDefault, $expertOptions]): ?>
<label class="admin-field"><span><?= h($expertFieldLabel) ?></span><select name="<?= h($expertKey) ?>">
<?php foreach ($expertOptions as $expertValue => $expertOption): ?>
<option value="<?= h($expertValue) ?>"<?= $expertValues[$expertKey] === $expertValue ? ' selected' : '' ?>><?= h($expertOption) ?></option>
<?php endforeach; ?>
</select></label>
<?php endforeach; ?>
</div>
</details>
<?php endforeach; ?>
