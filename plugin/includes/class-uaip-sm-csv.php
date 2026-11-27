<?php
/**
 * CSV reading and writing the way spreadsheets expect: comma, semicolon or tab separated,
 * UTF-8 with or without BOM (or Windows-1252, as older Excel saves it), and cells that
 * Excel would run as formulas made harmless on export.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CSV helpers.
 */
final class Uaip_Sm_Csv {

	/**
	 * Looks at the start of a file: separator, encoding and the header row.
	 *
	 * @param string $path File.
	 * @return array{delimiter:string,encoding:string,headers:string[],data_offset:int}|WP_Error
	 */
	public static function inspect( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading an uploaded file line by line.
		$h = fopen( $path, 'rb' );
		if ( ! $h ) {
			return new WP_Error( 'uaip_sm_csv', __( 'The file could not be read.', 'uaip-simple-membership' ) );
		}
		$sample = (string) fread( $h, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$bom = 0 === strpos( $sample, "\xEF\xBB\xBF" ) ? 3 : 0;
		$utf = function_exists( 'mb_check_encoding' ) ? mb_check_encoding( substr( $sample, $bom, 60000 ), 'UTF-8' ) || ! preg_match( '/[\x80-\xFF]/', $sample ) : true;

		// The separator that splits the first line into the most columns (outside quotes).
		$first = strtok( substr( $sample, $bom ), "\r\n" );
		$first = preg_replace( '/"[^"]*"/', '""', (string) $first );
		$best  = ',';
		$count = 0;
		foreach ( array( ',', ';', "\t" ) as $d ) {
			$n = substr_count( $first, $d );
			if ( $n > $count ) {
				$best  = $d;
				$count = $n;
			}
		}

		$meta = array(
			'delimiter'   => $best,
			'encoding'    => $utf ? 'UTF-8' : 'Windows-1252',
			'headers'     => array(),
			'data_offset' => $bom,
		);
		$row  = self::read_row( $path, $meta, $bom );
		if ( null === $row ) {
			return new WP_Error( 'uaip_sm_csv', __( 'The file is empty.', 'uaip-simple-membership' ) );
		}
		$meta['headers']     = array_map( 'trim', $row['cells'] );
		$meta['data_offset'] = $row['next'];
		if ( count( array_filter( $meta['headers'], 'strlen' ) ) < 1 ) {
			return new WP_Error( 'uaip_sm_csv', __( 'The first row must hold the column titles.', 'uaip-simple-membership' ) );
		}
		return $meta;
	}

	/**
	 * Reads the next non-empty row from a byte offset.
	 *
	 * @param string              $path   File.
	 * @param array<string,mixed> $meta   From inspect().
	 * @param int                 $offset Byte offset.
	 * @return array{cells:string[],next:int}|null Null at the end of the file.
	 */
	public static function read_row( $path, $meta, $offset ) {
		$rows = self::read_rows( $path, $meta, $offset, 1 );
		return array() === $rows['rows'] ? null : array(
			'cells' => $rows['rows'][0],
			'next'  => $rows['next'],
		);
	}

	/**
	 * Reads up to $limit non-empty rows from a byte offset.
	 *
	 * @param string              $path   File.
	 * @param array<string,mixed> $meta   From inspect().
	 * @param int                 $offset Byte offset.
	 * @param int                 $limit  Rows.
	 * @return array{rows:array<int,string[]>,next:int,eof:bool}
	 */
	public static function read_rows( $path, $meta, $offset, $limit ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading an uploaded file line by line.
		$h   = fopen( $path, 'rb' );
		$out = array(
			'rows' => array(),
			'next' => $offset,
			'eof'  => true,
		);
		if ( ! $h ) {
			return $out;
		}
		fseek( $h, $offset );
		while ( count( $out['rows'] ) < $limit ) {
			$cells = fgetcsv( $h, 0, (string) $meta['delimiter'], '"', '' );
			if ( false === $cells ) {
				break;
			}
			if ( array( null ) === $cells || '' === trim( implode( '', array_map( 'strval', $cells ) ) ) ) {
				continue;
			}
			$cells = array_map( 'strval', $cells );
			if ( 'UTF-8' !== $meta['encoding'] && function_exists( 'mb_convert_encoding' ) ) {
				$cells = array_map(
					static function ( $c ) {
						return (string) mb_convert_encoding( $c, 'UTF-8', 'Windows-1252' );
					},
					$cells
				);
			}
			$out['rows'][] = $cells;
		}
		$out['next'] = (int) ftell( $h );
		$out['eof']  = feof( $h ) || false === fgetcsv( $h, 0, (string) $meta['delimiter'], '"', '' );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}

	/**
	 * Counts the data rows of a file (non-empty rows after the header).
	 *
	 * @param string              $path File.
	 * @param array<string,mixed> $meta From inspect().
	 * @return int
	 */
	public static function count_rows( $path, $meta ) {
		$n      = 0;
		$offset = (int) $meta['data_offset'];
		do {
			$chunk   = self::read_rows( $path, $meta, $offset, 500 );
			$n      += count( $chunk['rows'] );
			$changed = $chunk['next'] !== $offset;
			$offset  = $chunk['next'];
		} while ( ! $chunk['eof'] && $changed );
		return $n;
	}

	/**
	 * A cell value made safe for spreadsheets: text that Excel or LibreOffice would read as a
	 * formula gets a leading apostrophe. Phone numbers and negative amounts stay as they are.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function safe_cell( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		$first = $value[0];
		if ( in_array( $first, array( '=', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}
		if ( ( '+' === $first || '-' === $first ) && ! preg_match( '/^[+\-][0-9 ().\-]*$/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
