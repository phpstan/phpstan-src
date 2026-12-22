<?php
namespace Illuminate;
final class Env { public static function boot(): void { throw new \RuntimeException("Database file at path [database.sqlite] does not exist."); } }
