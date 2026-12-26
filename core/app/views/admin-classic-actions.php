<?php
/** Nur die Anzeige. Die POST-Verarbeitung entscheidet separat über die Berechtigung. */
?>
<div class="admin-form-actions" aria-label="Aktionen für den aktuellen Inhalt">
<button class="admin-button admin-button--primary" type="submit" name="status" value="draft">Entwurf speichern</button>
<button class="admin-button" type="submit" form="content-editor" formaction="preview.php" formtarget="_blank" formnovalidate name="preview" value="inputs">Aktuelle Eingaben ansehen (neuer Tab)</button>
<button class="admin-button" type="submit" name="editor_check" value="1">Aktuelle Eingaben prüfen, ohne zu speichern</button>
<?php if ($canPublishClassic): ?>
<button class="admin-button" type="submit" name="status" value="published">Veröffentlichen</button>
<?php endif; ?>
</div>
<p class="admin-field-help">Ein Entwurf ändert die öffentliche Fassung nicht. Vorschau und Prüfung speichern nichts.</p>
