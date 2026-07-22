<?php
/**
 * Thrown from deep inside a clone (build / upload / poll) when the user has requested
 * cancellation, so the runner can unwind cleanly and reset to idle instead of "failed".
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Cancelled extends \RuntimeException {}
