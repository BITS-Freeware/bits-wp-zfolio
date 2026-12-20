<?php
/**
 * Thrown in place of a redirect, which would exit.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

// phpcs:disable

final class Redirected extends \RuntimeException {

	public function __construct( public readonly string $location, public readonly int $status ) {
		parent::__construct( "Redirected to {$location}" );
	}
}
