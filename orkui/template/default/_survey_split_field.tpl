<?php
/**
 * One "split by" control: the select, plus the award, rank and knight options
 * a player split uses. Driven by script/survey-split.js. Shared by
 * Survey_results.tpl and Survey_crosstabs.tpl.
 *
 * $_sp: id        the select's id; the options use "{$prefix}-award" etc.
 *       prefix
 *       label
 *       none      wording of the empty choice
 *       hint      optional HTML hint under the select
 *       awards    group name => awards (SurveyPlayerSplit::awardChoices()); [] = no player splits
 *       questions list of {question_id, num, prompt}
 */
$_sp_p = htmlspecialchars($_sp['prefix']);
$_sp_hint = $_sp['hint'] ?? '';
?>
					<div class="svr-field">
						<label class="svr-field-label" for="<?=$_sp['id']?>"><?=$_sp['label']?></label>
						<select class="sv-select" id="<?=$_sp['id']?>"<?=$_sp_hint !== '' ? ' aria-describedby="' . $_sp['id'] . '-hint"' : ''?>>
							<option value=""><?=$_sp['none']?></option>
<?php if ($_sp['awards']) : ?>
							<optgroup label="About the player">
								<option value="p:tenure">Years played</option>
								<option value="p:kingdom">Kingdom</option>
								<option value="p:knighthood">Knighthood</option>
								<option value="p:award">An award&hellip;</option>
							</optgroup>
<?php endif; ?>
<?php if ($_sp['questions']) : ?>
							<optgroup label="A question in this survey">
<?php foreach ($_sp['questions'] as $_c) : ?>
							<option value="<?=(int) $_c['question_id']?>">Q<?=(int) $_c['num']?> &middot; <?=htmlspecialchars($_c['prompt'] !== '' ? $_c['prompt'] : ('Question ' . $_c['question_id']))?></option>
<?php endforeach; ?>
							</optgroup>
<?php endif; ?>
						</select>
<?php if ($_sp_hint !== '') : ?>
						<p class="svr-field-hint" id="<?=$_sp['id']?>-hint"><?=$_sp_hint?></p>
<?php endif; ?>
<?php if ($_sp['awards']) : ?>
						<div class="svr-split-opts" id="<?=$_sp_p?>-award-wrap" hidden>
							<label class="svr-field-label" for="<?=$_sp_p?>-award">Award</label>
							<select class="sv-select" id="<?=$_sp_p?>-award" data-aw-placeholder="Choose an award&hellip;">
								<option value="">Choose an award&hellip;</option>
<?php foreach ($_sp['awards'] as $_g => $_list) : ?>
								<optgroup label="<?=htmlspecialchars($_g)?>">
<?php 	foreach ($_list as $_a) : ?>
									<option value="<?=htmlspecialchars($_a['key'])?>"<?=$_a['key'][0] === 'a' ? ' data-award-id="' . (int) substr($_a['key'], 1) . '"' : ''?><?=$_a['ladder'] ? ' data-is-ladder="1"' : ''?><?=$_g === 'Knighthoods' ? ' data-knight="1"' : ''?>><?=htmlspecialchars($_a['name'])?></option>
<?php 	endforeach; ?>
								</optgroup>
<?php endforeach; ?>
							</select>
						</div>
						<div class="svr-split-opts" id="<?=$_sp_p?>-cuts-wrap" hidden>
							<label class="svr-field-label" for="<?=$_sp_p?>-cuts">Start a new group at rank</label>
							<input type="text" class="sv-input" id="<?=$_sp_p?>-cuts" value="4, 8" autocomplete="off" aria-describedby="<?=$_sp_p?>-cuts-hint">
							<p class="svr-field-hint" id="<?=$_sp_p?>-cuts-hint" aria-live="polite"></p>
						</div>
						<div class="svr-split-opts" id="<?=$_sp_p?>-knights-wrap" hidden>
							<label class="svr-field-label" for="<?=$_sp_p?>-knights">Knights</label>
							<select class="sv-select" id="<?=$_sp_p?>-knights">
								<option value="none">Not separated</option>
								<option value="any">One knights group</option>
								<option value="each">A group per knighthood</option>
							</select>
						</div>
<?php endif; ?>
					</div>
