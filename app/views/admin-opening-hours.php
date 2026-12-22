<fieldset class="admin-field admin-field--full" data-hours-block-builder>
<legend>Funktionsbaustein: Öffnungszeiten</legend>
<details><summary>Wochenplan eintragen</summary>
<label class="admin-field"><span>Zeitzone</span><input type="text" data-hours-timezone value="Europe/Berlin" maxlength="64"></label>
<p class="admin-field-help">Leere Tage gelten als geschlossen. Bei einer Mittagspause beide Zeitspannen eintragen. An Blocktext allein wird nichts veröffentlicht.</p>
<?php foreach (['mon'=>'Montag','tue'=>'Dienstag','wed'=>'Mittwoch','thu'=>'Donnerstag','fri'=>'Freitag','sat'=>'Samstag','sun'=>'Sonntag'] as $day => $dayLabel): ?>
<fieldset class="admin-field" data-hours-day="<?= h($day) ?>">
<legend><?= h($dayLabel) ?></legend>
<?php for ($slot = 1; $slot <= 2; $slot++): ?>
<div class="admin-inline-media" data-hours-range>
<label>Beginn <?= $slot ?> <input type="time" data-hours-start></label>
<label>Ende <?= $slot ?> <input type="time" data-hours-end></label>
</div>
<?php endfor; ?>
</fieldset>
<?php endforeach; ?>
<label class="admin-field"><span>Stand der letzten Prüfung</span><input type="date" data-hours-checked-at></label>
<label class="admin-field"><span>Anfahrt</span><textarea data-hours-directions rows="3" maxlength="2000" placeholder="Adresse, ÖPNV oder Parkmöglichkeiten"></textarea></label>
<label class="admin-field"><span>Vertretung</span><textarea data-hours-representation rows="3" maxlength="1200" placeholder="Öffentliche Information zur Vertretung"></textarea></label>
<fieldset class="admin-field" data-hours-closures>
<legend>Schließtage</legend>
<div data-hours-closure-list>
<fieldset class="admin-field" data-hours-closure-row>
<legend>Schließtag</legend>
<label class="admin-field"><span>Datum</span><input type="date" data-hours-closure-date></label>
<label class="admin-field"><span>Grund (optional)</span><input type="text" data-hours-closure-reason maxlength="240"></label>
<button class="admin-button" type="button" data-hours-remove-closure>Schließtag entfernen</button>
</fieldset>
</div>
<button class="admin-button" type="button" data-hours-add-closure>Schließtag ergänzen</button>
</fieldset>
<template data-hours-closure-template>
<fieldset class="admin-field" data-hours-closure-row>
<legend>Schließtag</legend>
<label class="admin-field"><span>Datum</span><input type="date" data-hours-closure-date></label>
<label class="admin-field"><span>Grund (optional)</span><input type="text" data-hours-closure-reason maxlength="240"></label>
<button class="admin-button" type="button" data-hours-remove-closure>Schließtag entfernen</button>
</fieldset>
</template>
<fieldset class="admin-field" data-hours-notices>
<legend>Befristete Hinweise</legend>
<p class="admin-field-help">Die Ortszeit muss zur gewählten Zeitzone passen. Für beide Zeitpunkte den UTC-Versatz des jeweiligen Datums eintragen, z. B. +01:00 im Winter und +02:00 im Sommer.</p>
<div data-hours-notice-list>
<fieldset class="admin-field" data-hours-notice-row>
<legend>Hinweis</legend>
<label class="admin-field"><span>Beginn (Ortszeit)</span><input type="datetime-local" step="1" data-hours-notice-from></label>
<label class="admin-field"><span>UTC-Versatz zum Beginn</span><input type="text" data-hours-notice-from-offset maxlength="6" placeholder="+01:00"></label>
<label class="admin-field"><span>Ende (Ortszeit, nicht mehr sichtbar)</span><input type="datetime-local" step="1" data-hours-notice-until></label>
<label class="admin-field"><span>UTC-Versatz zum Ende</span><input type="text" data-hours-notice-until-offset maxlength="6" placeholder="+01:00"></label>
<label class="admin-field"><span>Öffentlicher Hinweis</span><textarea data-hours-notice-text rows="2" maxlength="1200"></textarea></label>
<button class="admin-button" type="button" data-hours-remove-notice>Hinweis entfernen</button>
</fieldset>
</div>
<button class="admin-button" type="button" data-hours-add-notice>Hinweis ergänzen</button>
</fieldset>
<template data-hours-notice-template>
<fieldset class="admin-field" data-hours-notice-row>
<legend>Hinweis</legend>
<label class="admin-field"><span>Beginn (Ortszeit)</span><input type="datetime-local" step="1" data-hours-notice-from></label>
<label class="admin-field"><span>UTC-Versatz zum Beginn</span><input type="text" data-hours-notice-from-offset maxlength="6" placeholder="+01:00"></label>
<label class="admin-field"><span>Ende (Ortszeit, nicht mehr sichtbar)</span><input type="datetime-local" step="1" data-hours-notice-until></label>
<label class="admin-field"><span>UTC-Versatz zum Ende</span><input type="text" data-hours-notice-until-offset maxlength="6" placeholder="+01:00"></label>
<label class="admin-field"><span>Öffentlicher Hinweis</span><textarea data-hours-notice-text rows="2" maxlength="1200"></textarea></label>
<button class="admin-button" type="button" data-hours-remove-notice>Hinweis entfernen</button>
</fieldset>
</template>
<button class="admin-button" type="button" data-hours-insert disabled>Öffnungszeiten einsetzen</button>
<p class="admin-field-help" data-hours-feedback role="status"></p>
</details>
</fieldset>
