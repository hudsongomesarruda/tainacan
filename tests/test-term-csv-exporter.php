<?php

namespace Tainacan\Tests;

/**
 * Captures CSV output without creating exporter attachments.
 */
class Term_CSV_Exporter_Capture extends \Tainacan\Exporter\Term_Exporter {

	public $csv = '';

	public function append_to_file( $key, $data ) {
		$this->csv .= $data;
	}
}

/**
 * @group exporter
 * @group importer
 */
class Term_CSV_Exporter_Tests extends TAINACAN_UnitTestCase {

	private function taxonomy() {
		return $this->tainacan_entity_factory->create_entity( 'taxonomy', [
			'name' => 'CSV export test',
			'allow_insert' => 'yes',
			'status' => 'publish',
		], true );
	}

	private function exporter( $taxonomy, $options = [] ) {
		$exporter = new Term_CSV_Exporter_Capture();
		$exporter->set_options( array_merge( [ 'select_taxonomy' => $taxonomy->get_db_identifier() ], $options ) );
		return $exporter;
	}

	private function rows( $csv, $delimiter = ',', $escape = '' ) {
		$handle = fopen( 'php://temp', 'r+' );
		fwrite( $handle, $csv );
		rewind( $handle );
		$rows = [];
		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', $escape ) ) ) {
			$rows[] = $row;
		}
		fclose( $handle );
		return $rows;
	}

	public function test_default_format_preserves_positional_hierarchy_without_a_header() {
		$taxonomy = $this->taxonomy();
		$parent = wp_insert_term( 'Parent', $taxonomy->get_db_identifier(), [ 'description' => 'Parent description' ] );
		wp_insert_term( 'Child', $taxonomy->get_db_identifier(), [ 'description' => 'Child description', 'parent' => $parent['term_id'] ] );
		$exporter = $this->exporter( $taxonomy );
		$this->assertTrue( $exporter->exporting_terms() );
		$this->assertSame( [
			[ 'Parent', 'Parent description' ],
			[ '', 'Child', 'Child description' ],
		], $this->rows( $exporter->csv, ',', '\\' ) );
	}

	public function test_named_format_exports_ids_and_parents_using_the_selected_delimiter() {
		$taxonomy = $this->taxonomy();
		$name = 'A; "quoted" term';
		$description = "First line\nPath C:\\files\\";
		$parent = wp_insert_term( $name, $taxonomy->get_db_identifier(), [ 'description' => wp_slash( $description ) ] );
		$child = wp_insert_term( 'Child', $taxonomy->get_db_identifier(), [ 'parent' => $parent['term_id'] ] );
		$exporter = $this->exporter( $taxonomy, [ 'csv_format' => 'taxonomy', 'delimiter' => ';' ] );
		$this->assertTrue( $exporter->exporting_terms() );
		$this->assertSame( [
			[ 'special_term_id', 'name', 'description', 'special_parent' ],
			[ (string) $parent['term_id'], $name, $description, '0' ],
			[ (string) $child['term_id'], 'Child', '', (string) $parent['term_id'] ],
		], $this->rows( $exporter->csv, ';' ) );
	}

	public function test_empty_taxonomy_still_exports_a_header_in_named_format() {
		$exporter = $this->exporter( $this->taxonomy(), [ 'csv_format' => 'taxonomy' ] );
		$this->assertTrue( $exporter->exporting_terms() );
		$this->assertSame( [ [ 'special_term_id', 'name', 'description', 'special_parent' ] ], $this->rows( $exporter->csv ) );
	}

	public function test_export_can_be_reimported_to_update_without_duplicates_or_image_changes() {
		$taxonomy = $this->taxonomy();
		$parent = wp_insert_term( 'Parent', $taxonomy->get_db_identifier() );
		$child = wp_insert_term( 'Child', $taxonomy->get_db_identifier(), [ 'parent' => $parent['term_id'], 'description' => 'Before' ] );
		update_term_meta( $child['term_id'], 'header_image_id', '12345' );
		$exporter = $this->exporter( $taxonomy, [ 'csv_format' => 'taxonomy' ] );
		$this->assertTrue( $exporter->exporting_terms() );
		$rows = $this->rows( $exporter->csv );
		$this->assertSame( (string) $child['term_id'], $rows[2][0] );
		$rows[2][2] = 'After';
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['path'] );
		$path = $uploads['path'] . '/term-export-' . wp_generate_uuid4() . '.csv';
		try {
			$handle = fopen( $path, 'w' );
			foreach ( $rows as $row ) {
				fputcsv( $handle, $row, ',', '"', '' );
			}
			fclose( $handle );
			$importer = new \Tainacan\Importer\Taxonomy_CSV_Importer();
			$importer->set_options( [ 'select_taxonomy' => $taxonomy->get_db_identifier(), 'delimiter' => ',' ] );
			$this->assertTrue( $importer->set_tmp_file( $path ) );
			for ( $i = 0; $i < 20; $i++ ) {
				$result = $importer->run();
				if ( $importer->get_abort() || false === $result ) {
					break;
				}
			}
			$this->assertFalse( $importer->get_abort() );
			$this->assertTrue( $importer->is_finished() );
			$this->assertCount( 2, get_terms( [ 'taxonomy' => $taxonomy->get_db_identifier(), 'hide_empty' => false ] ) );
			$updated = get_term( $child['term_id'], $taxonomy->get_db_identifier() );
			$this->assertSame( 'After', $updated->description );
			$this->assertSame( (int) $parent['term_id'], (int) $updated->parent );
			$this->assertSame( '12345', get_term_meta( $child['term_id'], 'header_image_id', true ) );
		} finally {
			wp_delete_file( $path );
		}
	}

	public function test_invalid_format_or_delimiter_writes_no_csv() {
		$taxonomy = $this->taxonomy();
		foreach ( [ [ 'csv_format' => 'unknown' ], [ 'delimiter' => ';;' ] ] as $options ) {
			$exporter = $this->exporter( $taxonomy, $options );
			$this->assertFalse( $exporter->exporting_terms() );
			$this->assertTrue( $exporter->get_abort() );
			$this->assertSame( '', $exporter->csv );
		}
	}
}
