<?php

namespace Tainacan\Importer;

use Tainacan\Entities;
use Tainacan\Repositories;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * Imports terms using named CSV columns instead of positional hierarchy levels.
 */
class Taxonomy_CSV_Importer extends Term_Importer {

	protected $steps = [
		[ 'name' => 'Validate CSV', 'progress_label' => 'Validating CSV', 'callback' => 'prepare_csv' ],
		[ 'name' => 'Create Taxonomy', 'progress_label' => 'Creating taxonomy', 'callback' => 'create_taxonomy' ],
		[ 'name' => 'Import Terms', 'progress_label' => 'Importing terms', 'callback' => 'create_terms' ],
	];

	public function options_form() {
		return parent::options_form() . '<p class="help">' . esc_html__(
			'Use a header row: name, description, special_term_id, special_parent, special_thumbnail. Name is required. Parent accepts an existing term ID or a full path separated by >; import parents before children. Images must be public HTTP(S) URLs. An omitted column preserves its value when updating.',
			'tainacan'
		) . '</p>';
	}

	public function get_output() {
		$taxonomy = Repositories\Taxonomies::get_instance()->fetch_by_db_identifier( $this->get_transient( 'new_taxonomy' ) );
		if ( ! $taxonomy instanceof Entities\Taxonomy ) {
			return '';
		}
		return esc_html__( 'Target taxonomy:', 'tainacan' ) . ' <b>' . esc_html( $taxonomy->get_name() ) . '</b>';
	}

	public function validate_options() {
		$result = $this->validate_csv_delimiter();
		if ( true !== $result ) {
			return $result;
		}

		return parent::validate_options();
	}

	private function validate_csv_delimiter() {
		$delimiter = $this->get_option( 'delimiter' );

		if ( ! is_string( $delimiter ) || strlen( $delimiter ) !== 1 ) {
			return __( 'The CSV delimiter must be a single character.', 'tainacan' );
		}

		if ( in_array( $delimiter, [ "\r", "\n", '"', "\0" ], true ) ) {
			return __( 'The CSV delimiter cannot be a double quote, a line break, or a null byte.', 'tainacan' );
		}

		return true;
	}

	/**
	 * Validate the header before creating the target taxonomy.
	 */
	public function prepare_csv() {
		$result = $this->validate_csv_delimiter();
		if ( true !== $result ) {
			return $this->fail( $result );
		}
		$delimiter = $this->get_option( 'delimiter' );
		$handle = $this->open_tmp_file();
		if ( false === $handle ) {
			return $this->fail( __( 'Unable to read the CSV file.', 'tainacan' ) );
		}
		$header = fgetcsv( $handle, 0, $delimiter, '"', '' );
		$offset = ftell( $handle );
		fclose( $handle );
		if ( ! is_array( $header ) ) {
			return $this->fail( __( 'The CSV file must contain a header row.', 'tainacan' ) );
		}
		$header = array_map( 'trim', $header );
		$allowed = [ 'name', 'description', 'special_term_id', 'special_parent', 'special_thumbnail' ];
		if ( ! in_array( 'name', $header, true ) || count( $header ) !== count( array_unique( $header ) ) || array_diff( $header, $allowed ) ) {
			return $this->fail( __( 'Invalid CSV header: use unique supported column names, including name.', 'tainacan' ) );
		}
		$this->add_transient( 'csv_header', $header );
		$this->add_transient( 'csv_data_offset', $offset );
		$this->add_transient( 'csv_line', 1 );
		return true;
	}

	/**
	 * Resolve the existing taxonomy by its database identifier and check access.
	 */
	public function create_taxonomy() {
		$selected = $this->get_option( 'select_taxonomy' );
		if ( ! empty( $selected ) ) {
			$taxonomy = Repositories\Taxonomies::get_instance()->fetch_by_db_identifier( $selected );
			if ( ! $taxonomy instanceof Entities\Taxonomy || ! $taxonomy->can_edit() ) {
				return $this->fail( __( 'The target taxonomy does not exist or cannot be edited.', 'tainacan' ) );
			}
			$this->add_transient( 'new_taxonomy', $taxonomy->get_db_identifier() );
			return true;
		}
		return parent::create_taxonomy();
	}

	/**
	 * Import one record per background iteration; offsets survive serialization.
	 */
	public function create_terms() {
		$taxonomy = Repositories\Taxonomies::get_instance()->fetch_by_db_identifier( $this->get_transient( 'new_taxonomy' ) );
		if ( ! $taxonomy instanceof Entities\Taxonomy || ! $taxonomy->can_edit() ) {
			return $this->fail( __( 'The target taxonomy does not exist or cannot be edited.', 'tainacan' ) );
		}
		$handle = $this->open_tmp_file();
		if ( false === $handle ) {
			return $this->fail( __( 'Unable to read the CSV file.', 'tainacan' ) );
		}
		$offset = $this->get_in_step_count();
		if ( 0 !== fseek( $handle, $offset > 0 ? $offset : $this->get_transient( 'csv_data_offset' ) ) ) {
			fclose( $handle );
			return $this->fail( __( 'Unable to resume the CSV file.', 'tainacan' ) );
		}
		$this->set_current_step_total( filesize( $this->get_tmp_file() ) );
		$values = fgetcsv( $handle, 0, $this->get_option( 'delimiter' ), '"', '' );
		$offset = ftell( $handle );
		$eof = feof( $handle );
		fclose( $handle );
		if ( false === $values ) {
			return $eof ? true : $this->fail( __( 'Unable to read a CSV record.', 'tainacan' ) );
		}
		$line = (int) $this->get_transient( 'csv_line' ) + 1;
		$this->add_transient( 'csv_line', $line );
		if ( [ null ] === $values ) {
			return $offset;
		}
		$header = $this->get_transient( 'csv_header' );
		if ( count( $header ) !== count( $values ) ) {
			return $this->fail( __( 'The record has a different number of columns from the header.', 'tainacan' ) );
		}
		$row = array_combine( $header, $values );
		$new_image = 0;
		try {
			$slug = $taxonomy->get_db_identifier();
			$id = isset( $row['special_term_id'] ) ? trim( $row['special_term_id'] ) : '';
			if ( '' !== $id && ( ! ctype_digit( $id ) || (int) $id < 1 ) ) {
				throw new \RuntimeException( __( 'Invalid special_term_id.', 'tainacan' ) );
			}
			if ( '' !== $id ) {
				$wp_term = get_term( (int) $id, $slug );
				if ( ! $wp_term instanceof \WP_Term || $wp_term->taxonomy !== $slug ) {
					throw new \RuntimeException( __( 'special_term_id must identify an existing term in the target taxonomy.', 'tainacan' ) );
				}
				$term = new Entities\Term( $wp_term );
			} else {
				$term = new Entities\Term();
				$term->set_taxonomy( $slug );
			}
			if ( '' === trim( $row['name'] ) ) {
				throw new \RuntimeException( __( 'The term name is required.', 'tainacan' ) );
			}
			$term->set_name( trim( $row['name'] ) );
			if ( array_key_exists( 'description', $row ) ) {
				$term->set_description( $row['description'] );
			}
			if ( array_key_exists( 'special_parent', $row ) ) {
				$parent = $this->resolve_parent( trim( $row['special_parent'] ), $slug );
				$this->check_parent_chain( $parent, (int) $term->get_id(), $slug );
				$term->set_parent( $parent );
			}
			if ( ! $term->validate() ) {
				throw new \RuntimeException( wp_json_encode( $term->get_errors() ) );
			}
			$url = isset( $row['special_thumbnail'] ) ? trim( $row['special_thumbnail'] ) : '';
			if ( '' !== $url ) {
				if ( ! current_user_can( 'upload_files' ) || ! wp_http_validate_url( $url ) ) {
					throw new \RuntimeException( __( 'The image must have a public HTTP(S) URL and the user must be allowed to upload files.', 'tainacan' ) );
				}
				$new_image = \Tainacan\Media::get_instance()->insert_attachment_from_url( $url );
				if ( ! $new_image || is_wp_error( $new_image ) || ! wp_attachment_is_image( $new_image ) ) {
					throw new \RuntimeException( __( 'Unable to import the term image.', 'tainacan' ) );
				}
				$term->set_header_image_id( $new_image );
				if ( ! $term->validate() ) {
					throw new \RuntimeException( wp_json_encode( $term->get_errors() ) );
				}
			}
			$saved = Repositories\Terms::get_instance()->insert( $term );
			$this->add_log( ( '' === $id ? 'Created term: ' : 'Updated term: ' ) . $saved->get_id() );
		} catch ( \Exception $error ) {
			if ( is_numeric( $new_image ) && $new_image > 0 ) {
				wp_delete_attachment( (int) $new_image, true );
			}
			return $this->fail( $error->getMessage() );
		}
		return $offset;
	}

	/**
	 * Accept an internal ID or an exact root-to-parent path, never a fuzzy name.
	 */
	private function resolve_parent( $value, $taxonomy ) {
		if ( '' === $value || '0' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			$parent = get_term( (int) $value, $taxonomy );
			if ( $parent instanceof \WP_Term && $parent->taxonomy === $taxonomy ) {
				return (int) $parent->term_id;
			}
		} else {
			$parent_id = 0;
			foreach ( explode( '>', $value ) as $name ) {
				$name = trim( $name );
				if ( '' === $name ) {
					break;
				}
				$terms = get_terms( [ 'taxonomy' => $taxonomy, 'name' => $name, 'parent' => $parent_id, 'hide_empty' => false, 'number' => 2 ] );
				if ( is_wp_error( $terms ) || count( $terms ) !== 1 ) {
					break;
				}
				$parent_id = (int) $terms[0]->term_id;
				$name = null;
			}
			if ( null === $name ) {
				return $parent_id;
			}
		}
		throw new \RuntimeException( __( 'The parent must exist in the target taxonomy. Import parents before children.', 'tainacan' ) );
	}

	/**
	 * Reject self-parenting and cycles rather than relying on WordPress coercion.
	 */
	private function check_parent_chain( $parent, $term_id, $taxonomy ) {
		$visited = [];
		while ( $parent ) {
			if ( $parent === $term_id || isset( $visited[ $parent ] ) ) {
				throw new \RuntimeException( __( 'The parent relationship would create a cycle.', 'tainacan' ) );
			}
			$visited[ $parent ] = true;
			$ancestor = get_term( $parent, $taxonomy );
			if ( ! $ancestor instanceof \WP_Term || $ancestor->taxonomy !== $taxonomy ) {
				throw new \RuntimeException( __( 'Invalid parent taxonomy.', 'tainacan' ) );
			}
			$parent = (int) $ancestor->parent;
		}
	}

	/**
	 * Abort on invalid input; previously saved rows are retained.
	 */
	private function fail( $message ) {
		$line = (int) $this->get_transient( 'csv_line' );
		$this->add_error_log( 'CSV record ' . $line . ': ' . $message );
		$this->abort();
		return false;
	}
}
