<?php
// This block contains only a comment.
?>
<p>First block</p>
<?php
use DateTimeImmutable as Clock;

// This comment is followed by another closing tag.
?>
<p>Second block</p>
<?php
use Example\Missing as Alias;

/** @var Clock $clock */
$clock = new Clock();

/** @var Alias $missing */
$missing = new Alias();

/** @var Unimported $unimported */
$unimported = new Unimported();
