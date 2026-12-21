<?php declare(strict_types = 1);

/*
 * instructions: 1.158B
 * cycles: 1.452B
 * memory: 2.144MiB
 */

namespace Bug6948;

$row = [1];
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}

if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}

if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}

if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}

if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}

if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
if (rand()) {
	$row[] = $row;
}
