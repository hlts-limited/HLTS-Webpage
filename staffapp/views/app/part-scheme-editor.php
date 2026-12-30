<?php
/** The paste-in editor for a scheme's weeks. Expects $text. */
?>
<label>Weeks <span class="muted small">Copy the rows from Excel (with the header row: Week, Topic, Sub-topics, Practical, Project) and paste them here. Separate sub-topics with semicolons. A row with no week number belongs to the week above.</span>
  <textarea name="items" rows="14" class="mono" spellcheck="false"><?= staff_e($text) ?></textarea></label>
