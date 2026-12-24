<?php
/** Shared historical article blocks; values are inserted into the ordinary structured editor. */
?>
<fieldset class="admin-field admin-field--full" data-reading-block-builder="person">
<legend>Historische Person</legend>
<p class="admin-field-help">Nur belegte personenbezogene Angaben veröffentlichen; unbekannte Daten als solche kennzeichnen.</p>
<label class="admin-field"><span>Name</span><input type="text" data-reading-key="name" maxlength="180"></label>
<label class="admin-field"><span>Lebensdaten / Zeitangabe</span><input type="text" data-reading-key="lebensdaten" maxlength="120"></label>
<label class="admin-field"><span>Kurze Biografie</span><input type="text" data-reading-key="text" maxlength="1000"></label>
<label class="admin-field"><span>Quelle mit Fundstelle</span><input type="text" data-reading-key="quelle" maxlength="400"></label>
<button class="admin-button" type="button" data-reading-insert disabled>Personenkarte einsetzen</button>
<p class="admin-field-help" data-reading-feedback role="status"></p>
<noscript><p class="admin-field-help">Im strukturierten Text eine eigene Zeile <code>:::block person {"name":"Name","lebensdaten":"Zeit","text":"Biografie","quelle":"Quelle mit Fundstelle"}</code> verwenden.</p></noscript>
</fieldset>
<fieldset class="admin-field admin-field--full" data-reading-block-builder="source-note">
<legend>Quellenhinweis</legend>
<label class="admin-field"><span>Beleg mit genauer Fundstelle</span><input type="text" data-reading-key="beleg" maxlength="400"></label>
<label class="admin-field"><span>Einordnung oder Unsicherheit</span><input type="text" data-reading-key="hinweis" maxlength="700"></label>
<button class="admin-button" type="button" data-reading-insert disabled>Quellenhinweis einsetzen</button>
<p class="admin-field-help" data-reading-feedback role="status"></p>
<noscript><p class="admin-field-help">Im strukturierten Text eine eigene Zeile <code>:::block source-note {"beleg":"Quelle mit Fundstelle","hinweis":"Einordnung"}</code> verwenden.</p></noscript>
</fieldset>
