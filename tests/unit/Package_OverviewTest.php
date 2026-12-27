<?php
/**
 * Material state tests.
 *
 * @package ForWP\Drive\Tests
 */

namespace ForWP\Drive\Tests;

use ForWP\Drive\Package\Package_Overview;
use PHPUnit\Framework\TestCase;

/**
 * @covers \ForWP\Drive\Package\Package_Overview
 */
class Package_OverviewTest extends TestCase {

	/**
	 * @param array<string, string> $statuses Network => status.
	 * @return array<string, mixed>
	 */
	private function summary( array $statuses, string $status = 'published', string $url = 'https://4wp.dev/x/' ): array {
		$platforms = array();
		foreach ( $statuses as $key => $value ) {
			$platforms[ $key ] = array(
				'status' => $value,
				'url'    => null,
			);
		}

		return Package_Overview::summarize(
			array(
				'original'  => array(
					'status' => $status,
					'url'    => $url,
				),
				'platforms' => $platforms,
			)
		);
	}

	public function test_crosspost_is_done_only_when_every_network_is_posted(): void {
		$done = $this->summary( array( 'x.com' => 'posted', 'dev.to' => 'posted' ) );
		$this->assertSame( 'done', Package_Overview::crosspost( $done['networks'] )['state'] );

		// A network added later reopens the material.
		$more = $this->summary( array( 'x.com' => 'posted', 'dev.to' => 'posted', 'bsky.app' => 'ready' ) );
		$this->assertSame(
			array( 'state' => 'in_progress', 'posted' => 2, 'total' => 3 ),
			Package_Overview::crosspost( $more['networks'] )
		);
	}

	public function test_skipped_networks_are_not_expected(): void {
		$summary = $this->summary( array( 'x.com' => 'posted', 'medium.com' => 'skip', 'dev.to' => 'skipped' ) );
		$this->assertSame(
			array( 'state' => 'done', 'posted' => 1, 'total' => 1 ),
			Package_Overview::crosspost( $summary['networks'] )
		);
		$this->assertSame( 'none', Package_Overview::crosspost( array() )['state'] );
	}

	public function test_site_state(): void {
		$published = $this->summary( array() );
		$draft     = $this->summary( array(), 'draft' );

		$this->assertSame( 'published', Package_Overview::site_state( $published, '', '4wp.dev' ) );
		$this->assertSame( 'unpublished', Package_Overview::site_state( $published, 'draft', '4wp.dev' ) );
		$this->assertSame( 'published', Package_Overview::site_state( $published, 'draft', '4wpdev.local' ) );
		$this->assertSame( 'published', Package_Overview::site_state( $draft, 'publish', '4wp.dev' ) );
		$this->assertSame( 'scheduled', Package_Overview::site_state( $draft, 'future', '4wp.dev' ) );
		$this->assertSame( 'unpublished', Package_Overview::site_state( $draft, '', '4wp.dev' ) );
	}

	public function test_malformed_meta_does_not_break_the_summary(): void {
		$summary = Package_Overview::summarize(
			array(
				'original'  => 'x',
				'platforms' => array( 'x.com' => 'posted', 'dev.to' => array( 'status' => array() ) ),
			)
		);
		$this->assertSame( '', $summary['status'] );
		$this->assertSame( array( 'dev.to' => array( 'status' => '', 'url' => '' ) ), $summary['networks'] );
	}

	/**
	 * @param array<string, string> $statuses Network => status.
	 * @return array<string, mixed>
	 */
	private function row( string $path, string $site, array $statuses, bool $has_meta = true ): array {
		$networks = $this->summary( $statuses )['networks'];

		return array(
			'path'      => $path,
			'site'      => $site,
			'has_meta'  => $has_meta,
			'networks'  => $networks,
			'crosspost' => Package_Overview::crosspost( $networks ),
		);
	}

	public function test_every_material_is_in_exactly_one_group(): void {
		$groups = Package_Overview::by_group(
			array(
				$this->row( 'A/off', 'unpublished', array( 'x.com' => 'ready' ) ),
				$this->row( 'A/planned', 'scheduled', array() ),
				$this->row( 'A/far', 'published', array( 'x.com' => 'ready', 'dev.to' => 'ready', 'bsky.app' => 'ready' ) ),
				$this->row( 'A/near', 'published', array( 'x.com' => 'posted', 'dev.to' => 'ready' ) ),
				$this->row( 'A/done', 'published', array( 'x.com' => 'posted' ) ),
				$this->row( 'A/none', 'published', array() ),
				$this->row( 'notes.md', 'unpublished', array(), false ),
			)
		);

		$this->assertSame( array( 'A/off', 'A/planned' ), array_column( $groups['off_site'], 'path' ) );
		$this->assertSame( array( 'A/near', 'A/far' ), array_column( $groups['in_progress'], 'path' ) );
		$this->assertSame( array( 'A/done' ), array_column( $groups['done'], 'path' ) );
		$this->assertSame( array( 'A/none' ), array_column( $groups['no_networks'], 'path' ) );
		$this->assertSame( array( 'notes.md' ), array_column( $groups['no_meta'], 'path' ) );

		// All is the sum of the four states, without files that have no meta.json.
		$this->assertSame(
			array( 'A/near', 'A/far', 'A/off', 'A/planned', 'A/none', 'A/done' ),
			array_column( Package_Overview::all( $groups ), 'path' )
		);
	}

	public function test_remaining_networks_and_section(): void {
		$row = $this->row( 'Videos/x', 'published', array( 'x.com' => 'posted', 'dev.to' => 'ready', 'medium.com' => 'skip' ) );
		$this->assertSame( array( 'dev.to' ), Package_Overview::remaining( $row['networks'] ) );
		$this->assertSame( 'Videos', Package_Overview::section( $row ) );
		$this->assertSame( '', Package_Overview::section( array( 'path' => 'Notes.md' ) ) );
	}
}
