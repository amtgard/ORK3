<?php
/**
 * One ticket the viewer holds ($_ticket, from EventGate::GetTickets) and, when they are
 * not on the RSVP list, the invitation to join it. Only ever for the ticket's owner.
 */
?>
<div class="ev-ticket">
	<div class="ev-ticket-what">
		<?php if ($_ticket['OccurrenceStatus'] !== 'scheduled'): ?><span class="ev-off-pill"><?= strtoupper(htmlspecialchars($_ticket['OccurrenceStatus'])) ?></span><?php endif; ?>
		<span class="ev-paid-pill">PAID</span>
		<a href="<?= UIR ?>Event/detail/<?= (int)$_ticket['EventId'] ?>/<?= (int)$_ticket['EventCalendarDetailId'] ?>"><?= htmlspecialchars($_ticket['EventName']) ?></a>
		<span class="ev-ticket-for"><?= date('M j', strtotime($_ticket['EventStart'])) ?> · <?= htmlspecialchars(implode(', ', $_ticket['Tickets'])) ?></span>
	</div>
	<?php if ($_ticket['AskToRsvp']): ?>
	<form class="ev-ticket-ask" method="post" action="<?= UIR ?>Event/detail/<?= (int)$_ticket['EventId'] ?>/<?= (int)$_ticket['EventCalendarDetailId'] ?>/rsvp" onsubmit="this.querySelector('button').onclick=function(){return false}">
		<p>It looks like you're attending <?= htmlspecialchars($_ticket['EventName']) ?>! Confirm and join the RSVP list so your friends and fellow Amtgarders will know you're coming.</p>
		<button type="submit" name="status" value="going"><i class="fas fa-check-circle"></i> Join the RSVP list</button>
	</form>
	<?php endif; ?>
</div>
