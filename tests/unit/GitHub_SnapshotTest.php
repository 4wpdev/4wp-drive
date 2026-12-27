<?php
/**
 * Commit snapshot tests: listings without requests.
 *
 * @package ForWP\Drive\Tests
 */

namespace ForWP\Drive\Tests;

use ForWP\Drive\Api\GitHub_Client;
use PHPUnit\Framework\TestCase;

/**
 * @covers \ForWP\Drive\Api\GitHub_Client
 */
class GitHub_SnapshotTest extends TestCase {

	public function test_listing_has_files_and_folders_like_the_api(): void {
		$client = new GitHub_Client();
		$client->use_snapshot(
			array(
				'Videos/b/media/x.png' => 's1',
				'Videos/b/original.md' => 's2',
				'Videos/a.md'          => 's3',
				'Notes.md'             => 's4',
			)
		);

		$this->assertSame( array( 'Notes.md', 'Videos' ), array_column( $client->list_path( '' ), 'name' ) );
		$this->assertSame(
			array(
				array( 'type' => 'file', 'path' => 'Videos/a.md', 'name' => 'a.md' ),
				array( 'type' => 'dir', 'path' => 'Videos/b', 'name' => 'b' ),
			),
			$client->list_path( '/Videos/' )
		);
	}

	public function test_missing_path_is_an_error_but_not_a_failed_request(): void {
		$client = new GitHub_Client();
		$client->use_snapshot( array( 'a/meta.json' => 's1' ) );
		$before = GitHub_Client::failures();

		$this->assertTrue( is_wp_error( $client->get_file_contents( 'a/original.md' ) ) );
		$this->assertTrue( is_wp_error( $client->list_path( 'zzz' ) ) );
		$this->assertSame( $before, GitHub_Client::failures() );
	}
}
