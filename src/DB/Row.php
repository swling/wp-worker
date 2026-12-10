<?php
declare( strict_types=1 );

namespace App\DB;

use App\Cache\Invalidator;
use InvalidArgumentException;
use Medoo\Medoo;
use function apply_filters;
use function do_action;

/**
 * Single-table CRUD base: unified Medoo operations with filters / actions
 * wrapped around reads and writes.
 *
 * Conventions:
 * - Table names exclude the prefix; Medoo fills in the connection prefix
 *   automatically, so multi-site setups each hit their own database;
 * - Read methods find() / select() (including get / getBy) use a per-request
 *   read cache keyed by table + conditions + columns; identical reads within
 *   the same request do not hit the database again. Invalidation precision has
 *   two tiers: single-row reads on a primary key equality only change with
 *   that row and are precisely flushed when a write touches that key (inspired
 *   by wnd WPDB_Row_Cache::clean_row_cache, request-scoped only, never
 *   persisted); other conditional reads are sensitive to the whole table (any
 *   row change, insert or delete can rewrite the result) and are cleared on
 *   every write to the table; bulk writes that cannot locate a primary key
 *   clear the whole table. Persistent list-query caching is still handled by
 *   QueryApi via table generations;
 * - Writes execute in one statement with Medoo condition arrays; hooks are not
 *   fired per row with extra queries.
 *
 * Subclasses declare $table / $object / $primaryKey / $required and override
 * validation methods when needed. $object drives hook tags:
 * wkr_{object}_get_data, wkr_before_{object}_insert, etc.
 * Tables without an auto-increment key (e.g. association tables) declare
 * $autoIncrement = false, and insert then returns the affected row count
 * (1 / 0); $primaryKey may be left empty — get() and queryByFieldIds()
 * refuse to run, and row-level cache precision is carried by $uniqueKeys.
 *
 * Return value contract (callers use it to judge success):
 * - Reads return a row array on hit, null / empty array on miss; each method
 *   documents which cases are indistinguishable from failure.
 * - Writes return a positive integer on success (primary key or affected row
 *   count); 0 means nothing was written; a 0 from update / delete does not
 *   equal failure — MySQL also returns 0 when values are unchanged.
 * - Missing required columns or invalid arguments throw InvalidArgumentException;
 *   SQL errors surface as PDOException from Medoo. Neither is converted to
 *   0 / null, so callers never guess failure reasons from return values.
 */
abstract class Row {
	// Subclass config: table name excludes the prefix; object drives hook tags; required lists insert-time mandatory columns.
	protected string $table      = '';
	protected string $object     = '';
	protected string $primaryKey = 'ID';

	/** Whether the table has an auto-increment primary key; tables without one (e.g. composite-key association tables) declare false and insert returns the affected row count. */
	protected bool $autoIncrement = true;

	/**
	 * Unique keys of the table (mirrors wnd WPDB_Row's object_cache_fields,
	 * declared by subclasses): a string is a single unique column (e.g.
	 * 'user_login'), a string array is a composite unique tuple (e.g.
	 * ['object_id', 'user_id', 'type', 'status'] where all columns must match
	 * to form a unique identity). Declared keys upgrade equality reads to
	 * row-precise caching: the result only changes with the row carrying those
	 * key values, and writes flush by matching written values instead of
	 * clearing the whole table. Only declare keys that are truly unique,
	 * otherwise stale data will be read.
	 * @var array<int, string|array<int, string>>
	 */
	protected array $uniqueKeys = array();

	/** @var array<int, string> */
	protected array $required = array();

	protected LoggedMedoo $db;

	public function __construct() {
		global $wpdb;
		$this->db = $wpdb->medoo();
	}

	// ------------------------------------------------------------------
	// Reads: primary key / single condition / multi condition, with a get
	// filter that allows external short-circuiting.
	// ------------------------------------------------------------------

	/**
	 * Fetch a single row by primary key; find() carries the per-request read
	 * cache, so repeated reads of the same row do not query the database.
	 *
	 * @param int $id primary key value
	 * @return ?array<string, mixed> associative array on hit; null on miss.
	 */
	public function get( int $id ): ?array {
		if ( $this->primaryKey === '' ) {
			throw new InvalidArgumentException( "Table {$this->table} has no primary key; get() is not supported" );
		}
		return $this->find( array( $this->primaryKey => $id ) );
	}

	/**
	 * Fetch a single row by one condition.
	 *
	 * @param string $column column name
	 * @param mixed $value column value
	 * @return ?array<string, mixed> associative array on hit; null on miss.
	 */
	public function getBy( string $column, mixed $value ): ?array {
		return $this->find( array( $column => $value ) );
	}

	/**
	 * Fetch a single row. A non-null filter return value is used as the
	 * result directly without querying (and without reading the per-request
	 * cache — the whole point of a short-circuit hook is saving queries, so
	 * it only makes sense before a real query happens).
	 *
	 * After the filter passes, the per-request read cache applies: keyed by
	 * table + conditions + columns, identical reads within the same request
	 * do not query again; invalidation precision is decided by the entry's
	 * row-level identity (see RequestRowCache::readIdentity).
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns all columns by default.
	 * @return ?array<string, mixed> associative array on hit; null on miss, or when the filter returned a non-array value.
	 *                                Note: Medoo also returns false on query failure which is normalized to null,
	 *                                but in PDO-exception mode a real SQL error interrupts with an exception instead.
	 */
	public function find( array $where, ?array $columns = null ): ?array {
		$filtered = apply_filters( "wkr_{$this->object}_get_data", null, $where );
		if ( $filtered !== null ) {
			return is_array( $filtered ) ? $filtered : null;
		}

		$cacheKey = RequestRowCache::key( 'row', $where, $columns );
		$cached   = RequestRowCache::get( $this->table, $cacheKey );
		if ( $cached !== null ) {
			return $cached['result'];
		}

		$rowData = $this->db->get( $this->table, $columns ?? '*', $where );
		$rowData = is_array( $rowData ) && $rowData !== array() ? $rowData : null;

		// Row-level identity: primary key equality reads record ids; equality
		// reads on unique columns declared in $uniqueKeys record uniq (with
		// the result row's primary key in ids when hit, or uniq alone on an
		// empty result so a later insert with the same value clears it).
		// Other conditional reads are whole-table sensitive; both stay null.
		$identity = RequestRowCache::readIdentity( $where, $rowData, $this->primaryKey, $this->uniqueKeys );

		RequestRowCache::set( $this->table, $cacheKey, $rowData, $identity['ids'], $identity['uniq'] );

		return $rowData;
	}

	/**
	 * Fetch multiple rows. $where supports Medoo control keys such as ORDER /
	 * LIMIT; the per-request read cache applies (same as find()).
	 *
	 * @param array<string, mixed> $where
	 * @param ?array<int, string>  $columns
	 * @return array<int, array<string, mixed>> rows on hit; an empty array means miss or query failure,
	 *                                          which cannot be distinguished from the return value. Always
	 *                                          use empty() to test for hits.
	 */
	public function select( array $where = array(), ?array $columns = null ): array {
		$cacheKey = RequestRowCache::key( 'list', $where, $columns );
		$cached   = RequestRowCache::get( $this->table, $cacheKey );
		if ( $cached !== null ) {
			return $cached['result'];
		}

		$rows = $this->db->select( $this->table, $columns ?? '*', $where );
		$rows = is_array( $rows ) ? $rows : array();

		// Multi-row results are sensitive to the whole table (including rows
		// inserted later), so any write to the table clears them.
		RequestRowCache::set( $this->table, $cacheKey, $rows, null, null );

		return $rows;
	}

	/**
	 * Fetch multiple rows by an array of IDs on one column, replacing
	 * per-row single-condition queries.
	 *
	 * Empty values are filtered out and IDs deduplicated into a single IN
	 * query; this layer has no row-level cache and does no result backfill.
	 * Defaults to primary key descending order; $options may specify returned
	 * columns and sort direction for callers needing ascending order or a
	 * narrower column set.
	 *
	 * @param string $field column name
	 * @param array<int, mixed> $ids ID array
	 * @param array<string, mixed> $options columns whitelist (all columns by default), order direction ASC / DESC (DESC by default)
	 * @return array<int, array<string, mixed>> rows on hit; empty array when no valid IDs or no match.
	 * @throws InvalidArgumentException when order is not ASC / DESC, or columns is not an array.
	 */
	public function queryByFieldIds( string $field, array $ids, array $options = array() ): array {
		if ( $this->primaryKey === '' ) {
			throw new InvalidArgumentException( "Table {$this->table} has no primary key; queryByFieldIds() default ordering is not supported" );
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids === array() ) {
			return array();
		}

		$columns = $options['columns'] ?? null;
		$order   = strtoupper( (string) ( $options['order'] ?? 'DESC' ) );

		if ( $columns !== null && ! is_array( $columns ) ) {
			throw new InvalidArgumentException( 'queryByFieldIds columns must be an array' );
		}

		if ( $order !== 'ASC' && $order !== 'DESC' ) {
			throw new InvalidArgumentException( 'queryByFieldIds order must be ASC or DESC' );
		}

		return $this->select(
			array(
				$field  => $ids,
				'ORDER' => array( $this->primaryKey => $order ),
			),
			$columns
		);
	}

	/**
	 * Count matching rows.
	 *
	 * @param array<string, mixed> $where
	 * @return int number of matching rows; 0 may also mean query failure (Medoo null
	 *             normalized to 0), indistinguishable from the return value.
	 */
	public function count( array $where = array() ): int {
		return $this->db->count( $this->table, $where ) ?? 0;
	}

	/**
	 * Whether at least one row matches.
	 *
	 * @param array<string, mixed> $where
	 * @return bool true when present; false on miss or query failure (Medoo returns
	 *              false on failure), indistinguishable from each other.
	 */
	public function exists( array $where ): bool {
		return $this->db->has( $this->table, $where );
	}

	// ------------------------------------------------------------------
	// Writes: filter first, then before / after actions.
	// ------------------------------------------------------------------

	/**
	 * Insert a row.
	 *
	 * @param array<string, mixed> $data
	 * @return int auto-increment tables (default) return the new row's primary key (> 0) on
	 *             success; non-auto-increment tables ($autoIncrement = false) return the
	 *             affected row count (1). 0 means nothing was inserted, either because the
	 *             filter emptied the data, or the statement failed (null). Judge success by
	 *             a return value greater than 0.
	 * @throws InvalidArgumentException when a required column is missing.
	 */
	public function insert( array $data ): int {
		$data = apply_filters( "wkr_{$this->object}_insert_data", $data );
		if ( ! is_array( $data ) || $data === array() ) {
			return 0;
		}

		$this->assertRequired( $data );
		do_action( "wkr_before_{$this->object}_insert", $data );
		$statement = $this->db->insert( $this->table, $data );
		if ( $statement === null ) {
			return 0;
		}

		// Non-auto-increment tables have no lastInsertId (always 0), so the row
		// count is the success signal instead; a row number is not a primary key,
		// so invalidation passes null (whole-table clear) and row-level precision
		// is carried by $uniqueKeys uniq entries.
		if ( $this->autoIncrement ) {
			$id = (int) $this->db->id();
			$pk = $id > 0 ? $id : null;
		} else {
			$id = $statement->rowCount();
			$pk = null;
		}

		Invalidator::invalidate( $this->table );
		RequestRowCache::flush( $this->table, $pk, $data );
		do_action( "wkr_after_{$this->object}_inserted", $id, $data );
		return $id;
	}

	/**
	 * Update by conditions, returning the affected row count. Refuses to run
	 * on an empty $where to avoid accidentally rewriting the whole table.
	 *
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 * @return int actually changed rows. 0 means no rows changed: condition miss, MySQL
	 *             values unchanged, filter emptied the data, or empty $where; statement
	 *             failure (null) also returns 0. Therefore 0 must not be read as failure;
	 *             confirm success by querying the data.
	 */
	public function update( array $data, array $where ): int {
		$data = apply_filters( "wkr_{$this->object}_update_data", $data, $where );
		if ( ! is_array( $data ) || $data === array() || $where === array() ) {
			return 0;
		}

		do_action( "wkr_before_{$this->object}_update", $data, $where );
		$statement = $this->db->update( $this->table, $data, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			RequestRowCache::flush( $this->table, $this->affectedRowId( $where ), $data );
			do_action( "wkr_after_{$this->object}_updated", $where, $data, $affected );
		}
		return $affected;
	}

	/**
	 * Atomic increments / decrements on multiple columns; lower-bound
	 * conditions in $limits are applied within the same SQL statement.
	 *
	 * @param array<string, mixed> $where update conditions
	 * @param array<string, float> $data column name to delta mapping
	 * @param array<string, float> $limits column name to lower bound mapping; the database checks and decrements atomically
	 * @return int affected rows; 0 when conditions miss or a lower bound is not satisfied
	 * @throws InvalidArgumentException when a column name is invalid.
	 */
	public function incMultiple( array $where, array $data, array $limits = array() ): int {
		if ( $where === array() || $data === array() ) {
			return 0;
		}

		$updates = array();
		foreach ( $data as $column => $value ) {
			$this->assertColumnName( (string) $column );
			$updates[ $column ] = Medoo::raw( '<' . $column . '> + ' . sprintf( '%.3f', (float) $value ) );
		}

		foreach ( $limits as $column => $value ) {
			$this->assertColumnName( (string) $column );
			$where[ $column . '[>=]' ] = (float) $value;
		}

		do_action( "wkr_before_{$this->object}_update", $data, $where );
		$statement = $this->db->update( $this->table, $updates, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			// Atomic deltas only touch numeric columns: no rows are created or
			// removed and unique keys are untouched, so no written values needed.
			RequestRowCache::flush( $this->table, $this->affectedRowId( $where ), array() );
			do_action( "wkr_after_{$this->object}_updated", $where, $data, $affected );
		}
		return $affected;
	}

	/**
	 * Delete by conditions, returning the affected row count. Refuses to run
	 * on an empty $where to avoid accidentally deleting the whole table.
	 *
	 * Bulk deletions fire a single after action; subclasses should override
	 * when hooks need to see every deleted row.
	 *
	 * @param array<string, mixed> $where
	 * @return int actually deleted rows; 0 means nothing was deleted (condition miss,
	 *             empty $where), statement failure (null) also returns 0 and cannot be
	 *             distinguished from the return value — confirm by querying the data.
	 */
	public function delete( array $where ): int {
		if ( $where === array() ) {
			return 0;
		}

		do_action( "wkr_before_{$this->object}_delete", $where );
		$statement = $this->db->delete( $this->table, $where );
		if ( $statement === null ) {
			return 0;
		}

		$affected = $statement->rowCount();
		if ( $affected > 0 ) {
			Invalidator::invalidate( $this->table );
			RequestRowCache::flush( $this->table, $this->affectedRowId( $where ), array() );
			do_action( "wkr_after_{$this->object}_deleted", $where, $affected );
		}
		return $affected;
	}

	/**
	 * Infer the affected row's primary key from write conditions: delegates
	 * to RequestRowCache, where the decision logic belongs to cache identity.
	 * @param array<string, mixed> $where write conditions
	 * @return ?int affected row primary key; null when it cannot be located
	 */
	private function affectedRowId( array $where ): ?int {
		return RequestRowCache::affectedRowId( $where, $this->primaryKey );
	}

	// ------------------------------------------------------------------
	// Validation extension points.
	// ------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $data
	 * @return void no return value; throws InvalidArgumentException when a required column is missing
	 */
	protected function assertRequired( array $data ): void {
		foreach ( $this->required as $column ) {
			if ( ! isset( $data[ $column ] ) ) {
				throw new InvalidArgumentException( "Missing required column: {$column}" );
			}
		}
	}

	/**
	 * Column names used in raw SQL fragments are validated here to keep
	 * external input out of arithmetic expressions.
	 *
	 * @param string $column column name
	 * @return bool whether the name is a simple identifier
	 */
	private function isColumnName( string $column ): bool {
		return preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $column ) === 1;
	}

	/**
	 * @param string $column column name
	 * @return void throws InvalidArgumentException when the name is not a simple identifier
	 * @throws InvalidArgumentException when the column name is not a simple identifier.
	 */
	private function assertColumnName( string $column ): void {
		if ( ! $this->isColumnName( $column ) ) {
			throw new InvalidArgumentException( "Invalid column name: {$column}" );
		}
	}
}
