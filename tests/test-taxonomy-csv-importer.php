<?php

namespace Tainacan\Tests;

use Tainacan\Importer\Taxonomy_CSV_Importer;

/**
 * @group importer
 */
class Taxonomy_CSV_Importer_Tests extends TAINACAN_UnitTestCase {

	private $source_files = [];

	public function tearDown(): void {
		foreach ( $this->source_files as $path ) {
			wp_delete_file( $path );
		}
		parent::tearDown();
	}

	private function taxonomy() {
		return $this->tainacan_entity_factory->create_entity( 'taxonomy', [
			'name' => 'CSV taxonomy ' . wp_generate_uuid4(),
			'allow_insert' => 'yes',
			'status' => 'publish',
		], true );
	}

	private function importer( $taxonomy, $rows, $delimiter = ',', $bom = false ) {
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['path'] );
		$path = $uploads['path'] . '/issue883-' . wp_generate_uuid4() . '.csv';
		$this->source_files[] = $path;
		$handle = fopen( $path, 'w' );
		if ( $bom ) {
			fwrite( $handle, "\xEF\xBB\xBF" );
		}
		foreach ( $rows as $row ) {
			fputcsv( $handle, $row, $delimiter, '"', '' );
		}
		fclose( $handle );
		$importer = new Taxonomy_CSV_Importer();
		$this->assertTrue( $importer->set_tmp_file( $path ) );
		$importer->set_options( [ 'select_taxonomy' => $taxonomy->get_db_identifier(), 'delimiter' => $delimiter ] );
		return $importer;
	}

	private function finish( $importer, $reconstruct = false ) {
		for ( $i = 0; $i < 100; $i++ ) {
			$result = $importer->run();
			if ( $importer->get_abort() || false === $result ) {
				return $importer;
			}
			if ( $reconstruct ) {
				$importer = new Taxonomy_CSV_Importer( $importer->_to_Array( true ) );
			}
		}
		$this->fail( 'The importer did not terminate.' );
	}

	private function terms( $taxonomy ) {
		return get_terms( [ 'taxonomy' => $taxonomy->get_db_identifier(), 'hide_empty' => false ] );
	}

	public function test_registration_keeps_the_legacy_importer_available() {
		$handler = \Tainacan\Importer_Handler::get_instance();
		$this->assertInstanceOf( Taxonomy_CSV_Importer::class, $handler->initialize_importer( 'taxonomy_csv' ) );
		$this->assertSame( \Tainacan\Importer\Term_Importer::class, get_class( $handler->initialize_importer( 'terms' ) ) );
	}

	public function test_bom_semicolon_hierarchy_and_resume_between_requests() {
		$taxonomy = $this->taxonomy();
		$importer = $this->importer( $taxonomy, [
			[ 'description', 'special_parent', 'name' ],
			[ 'Root description', '', 'Animals' ],
			[ 'Child description', 'Animals', 'Mammals' ],
			[ 'Grandchild description', 'Animals > Mammals', 'Whales' ],
		], ';', true );
		$importer = $this->finish( $importer, true );
		$this->assertFalse( $importer->get_abort() );
		$this->assertCount( 3, $this->terms( $taxonomy ) );
		$root = get_term_by( 'name', 'Animals', $taxonomy->get_db_identifier() );
		$child = get_term_by( 'name', 'Mammals', $taxonomy->get_db_identifier() );
		$grandchild = get_term_by( 'name', 'Whales', $taxonomy->get_db_identifier() );
		$this->assertSame( (int) $root->term_id, (int) $child->parent );
		$this->assertSame( (int) $child->term_id, (int) $grandchild->parent );
		$this->assertSame( 'Child description', $child->description );
	}

	public function test_update_by_id_preserves_omitted_fields_and_does_not_duplicate_terms() {
		$taxonomy = $this->taxonomy();
		$created = wp_insert_term( 'Original', $taxonomy->get_db_identifier(), [ 'description' => 'Preserved' ] );
		$id = $created['term_id'];
		foreach ( [ 1, 2 ] as $run ) {
			$importer = $this->finish( $this->importer( $taxonomy, [
				[ 'name', 'special_term_id' ],
				[ 'Renamed', $id ],
			] ) );
			$this->assertFalse( $importer->get_abort() );
		}
		$this->assertCount( 1, $this->terms( $taxonomy ) );
		$term = get_term( $id, $taxonomy->get_db_identifier() );
		$this->assertSame( 'Renamed', $term->name );
		$this->assertSame( 'Preserved', $term->description );
	}

	public function test_update_can_clear_description_and_move_term_to_root() {
		$taxonomy = $this->taxonomy();
		$parent = wp_insert_term( 'Parent', $taxonomy->get_db_identifier() );
		$child = wp_insert_term( 'Child', $taxonomy->get_db_identifier(), [ 'parent' => $parent['term_id'], 'description' => 'Clear me' ] );
		$importer = $this->finish( $this->importer( $taxonomy, [
			[ 'name', 'special_term_id', 'description', 'special_parent' ],
			[ 'Child', $child['term_id'], '', '' ],
		] ) );
		$this->assertFalse( $importer->get_abort() );
		$term = get_term( $child['term_id'], $taxonomy->get_db_identifier() );
		$this->assertSame( '', $term->description );
		$this->assertSame( 0, (int) $term->parent );
	}

	public function test_update_rejects_an_id_from_another_taxonomy() {
		$taxonomy = $this->taxonomy();
		$other = $this->taxonomy();
		$created = wp_insert_term( 'Untouched', $other->get_db_identifier() );
		$importer = $this->finish( $this->importer( $taxonomy, [
			[ 'name', 'special_term_id' ],
			[ 'Wrong update', $created['term_id'] ],
		] ) );
		$this->assertTrue( $importer->get_abort() );
		$this->assertCount( 0, $this->terms( $taxonomy ) );
		$this->assertSame( 'Untouched', get_term( $created['term_id'] )->name );
	}

	public function test_missing_update_id_does_not_fall_back_to_creation() {
		$taxonomy = $this->taxonomy();
		$importer = $this->finish( $this->importer( $taxonomy, [
			[ 'name', 'special_term_id' ],
			[ 'Do not create', 2147483647 ],
		] ) );
		$this->assertTrue( $importer->get_abort() );
		$this->assertCount( 0, $this->terms( $taxonomy ) );
	}

	public function test_parent_from_another_taxonomy_is_rejected() {
		$taxonomy = $this->taxonomy();
		$other = $this->taxonomy();
		$parent = wp_insert_term( 'Wrong parent', $other->get_db_identifier() );
		$importer = $this->finish( $this->importer( $taxonomy, [
			[ 'name', 'special_parent' ],
			[ 'Do not create', $parent['term_id'] ],
		] ) );
		$this->assertTrue( $importer->get_abort() );
		$this->assertCount( 0, $this->terms( $taxonomy ) );
	}

	public function test_descendant_cannot_become_its_ancestors_parent() {
		$taxonomy = $this->taxonomy();
		$parent = wp_insert_term( 'Parent', $taxonomy->get_db_identifier() );
		$child = wp_insert_term( 'Child', $taxonomy->get_db_identifier(), [ 'parent' => $parent['term_id'] ] );
		$importer = $this->finish( $this->importer( $taxonomy, [
			[ 'name', 'special_term_id', 'special_parent' ],
			[ 'Parent', $parent['term_id'], $child['term_id'] ],
		] ) );
		$this->assertTrue( $importer->get_abort() );
		$this->assertSame( 0, (int) get_term( $parent['term_id'] )->parent );
	}

	public function test_invalid_headers_abort_before_creating_a_taxonomy() {
		$taxonomy = $this->taxonomy();
		foreach ( [ [ 'name', 'name' ], [ 'description' ], [ 'name', 'unknown' ] ] as $header ) {
			$importer = $this->importer( $taxonomy, [ $header ] );
			$importer->set_options( [ 'select_taxonomy' => '', 'new_taxonomy' => 'Must not be created', 'delimiter' => ',' ] );
			$importer = $this->finish( $importer );
			$this->assertTrue( $importer->get_abort() );
			$this->assertNull( $importer->get_transient( 'new_taxonomy' ) );
		}
	}

	public function test_user_without_taxonomy_permission_cannot_import() {
		$taxonomy = $this->taxonomy();
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$importer = $this->finish( $this->importer( $taxonomy, [ [ 'name' ], [ 'Forbidden' ] ] ) );
		$this->assertTrue( $importer->get_abort() );
		$this->assertCount( 0, $this->terms( $taxonomy ) );
	}

	public function test_invalid_rows_do_not_save_the_failing_record() {
		foreach ( [
			[ [ 'name', 'description' ], [ 'Wrong column count' ] ],
			[ [ 'name', 'description' ], [ '', 'Empty name' ] ],
			[ [ 'name', 'special_parent' ], [ 'Orphan', 'Missing parent' ] ],
			[ [ 'name', 'special_term_id' ], [ 'Invalid ID', '-1' ] ],
			[ [ 'name', 'special_thumbnail' ], [ 'Invalid image', 'file:///etc/passwd' ] ],
		] as $rows ) {
			$taxonomy = $this->taxonomy();
			$importer = $this->finish( $this->importer( $taxonomy, $rows ) );
			$this->assertTrue( $importer->get_abort() );
			$this->assertCount( 0, $this->terms( $taxonomy ) );
		}
	}

	public function test_duplicate_creation_stops_without_rolling_back_previous_rows() {
		$taxonomy = $this->taxonomy();
		$importer = $this->finish( $this->importer( $taxonomy, [
			[ 'name' ], [ 'Duplicate' ], [ 'Duplicate' ], [ 'Not reached' ],
		] ) );
		$this->assertTrue( $importer->get_abort() );
		$this->assertCount( 1, $this->terms( $taxonomy ) );
	}

	public function test_creation_in_a_new_taxonomy() {
		$taxonomy = $this->taxonomy();
		$importer = $this->importer( $taxonomy, [ [ 'name' ], [ 'New root' ] ] );
		$importer->set_options( [ 'new_taxonomy' => 'Created from CSV', 'select_taxonomy' => '', 'delimiter' => ',' ] );
		$importer = $this->finish( $importer );
		$this->assertFalse( $importer->get_abort() );
		$target = \Tainacan\Repositories\Taxonomies::get_instance()->fetch_by_db_identifier( $importer->get_transient( 'new_taxonomy' ) );
		$this->assertInstanceOf( \Tainacan\Entities\Taxonomy::class, $target );
		$this->assertCount( 1, $this->terms( $target ) );
	}
}
