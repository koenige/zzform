<?php 

/**
 * zzform
 * extract functions for zzwrap: scan table/form/field definitions
 *
 * Part of »Zugzwang Project«
 * https://www.zugzwang.org/modules/zzform
 *
 * @author Gustaf Mossakowski <gustaf@koenige.org>
 * @copyright Copyright © 2026 Gustaf Mossakowski
 * @license http://opensource.org/licenses/lgpl-3.0.html LGPL-3.0
 */


/**
 * Register zzform extract handlers
 *
 * @return array list of handler definitions
 */
function zz_extract_register() {
	return [
		[
			'match' => ['zzbrick_tables/*.php', 'zzbrick_forms/*.php', 'zzform_subs/*.php', 'zzform_field/*.php'],
			'scan' => 'zz_extract_table_fields',
		],
	];
}

/**
 * Scan a table/form/field definition file for translatable $zz values
 *
 * Extracts string literals assigned to keys marked translate = 1 in
 * zz-fields.cfg ($zz['fields'][n][key], or $field[key] in zzform_field
 * scripts) and zz.cfg ($zz[key]).
 * In zzform_subs, the whole $zz array becomes the parent field, so
 * top-level $zz[key] is extracted for the same translatable field keys.
 * if/unless blocks merge into the parent $zz or field, so the same keys
 * are extracted under $zz['if'][n] and $zz['unless'][n] as well.
 * Skips assignments whose value is a function call, variable, or boolean.
 * A variable with a null-coalescing string fallback ($var ?? 'literal')
 * contributes that literal.
 *
 * @param string $content file contents with Unix line endings
 * @param string $relative_path path relative to package folder
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_table_fields($content, $relative_path, &$entries) {
	$pot = wrap_extract_translate_pot($content);
	$field_keys = zz_extract_translatable_field_keys();
	$zz_keys = zz_extract_translatable_zz_keys();
	$enum_skip = zz_extract_enum_skip_indices($content);
	$set_skip = zz_extract_enum_skip_indices($content, 'set');

	// $zz['fields'][n]['key'] = 'value';  n = number or $no (form scripts)
	// $zz['fields'][n]['fields'][sub]['key'] = 'value';
	// $zz['fields'][n]['key'][] = 'value';
	// $zz['fields'][n]['key']['subkey'] = 'value';
	// $zz['fielddefs'][$i][n]['key'] = 'value';  per-record field overrides
	// $field['key'] = 'value';  shortcut for $zz['fields'][$no] in zzform_field scripts
	// same keys under ['if'][n] / ['unless'][n]
	$condition = zz_extract_condition_suffix();
	foreach ($field_keys as $key) {
		if ($key === 'enum') {
			$pattern = '/'.zz_extract_fields_prefix().$condition.'\[\'enum\'\]'
				. '(\[\]|\[\'[^\']*\'\]|\["[^"]*"\])?\s*=\s*/';
		} else {
			$pattern = '/'.zz_extract_fields_prefix().$condition.'\[\''
				. preg_quote($key, '/')
				. '\'\](\[\]|\[\'[^\']*\'\]|\["[^"]*"\])?\s*=\s*/';
		}
		if (!preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) continue;

		foreach ($matches[0] as $index => $match) {
			if ($key === 'enum') {
				if (isset($enum_skip[$matches[1][$index][0]])) continue;
			} elseif ($key === 'set') {
				if (isset($set_skip[$matches[1][$index][0]])) continue;
			}
			$array_suffix = $matches[2][$index][0];

			$value_offset = $match[1] + strlen($match[0]);
			$is_array_push = ($array_suffix === '[]');
			zz_extract_assignment_value(
				$content, $value_offset, $relative_path, $pot, $key,
				$is_array_push, $entries
			);
		}
	}

	// $zz['key'] = 'value';
	// $zz['key']['subkey'] = 'value';
	// $zz['key'][]['subkey'] = 'value'; $zz['key'][] = ['subkey' => 'value'];
	// same keys under $zz['if'][n] / $zz['unless'][n]
	foreach ($zz_keys as $key)
		zz_extract_zz_key($content, $relative_path, $pot, $key, $entries);

	// zzform_subs: $zz[key] lands in $zz['fields'][$no][key]
	if (str_starts_with($relative_path, 'zzform_subs/')) {
		foreach ($field_keys as $key)
			zz_extract_zz_key($content, $relative_path, $pot, $key, $entries);
	}

	// implicit titles: field_name without explicit title
	zz_extract_implicit_titles($content, $relative_path, $pot, $entries);
}

/**
 * Field indices whose enum/set values are not translated (…_title, …_tsv or …_translate)
 *
 * When a field has top-level enum_title or set_title, display uses those labels
 * instead of enum/set values (see zz_field_enum_set()). enum_tsv / set_tsv build
 * values at runtime from TSV English strings. enum_translate / set_translate = false
 * shows the values as they are. Skip extracting literals for those fields.
 *
 * @param string $content file contents with Unix line endings
 * @param string $base_key 'enum' or 'set'
 * @return array<int, true> field index => true
 */
function zz_extract_enum_skip_indices($content, $base_key = 'enum') {
	$skip = [];
	$patterns = [
		'/'.zz_extract_fields_prefix().'\[\''.$base_key.'_title\'\]\s*=\s*/',
		'/'.zz_extract_fields_prefix().'\[\''.$base_key.'_tsv\'\]\s*=\s*/',
		'/'.zz_extract_fields_prefix().'\[\''.$base_key.'_translate\'\]\s*=\s*false\b/i',
	];
	foreach ($patterns as $pattern) {
		if (!preg_match_all($pattern, $content, $matches)) continue;
		foreach ($matches[1] as $field_index) {
			$skip[$field_index] = true;
		}
	}
	return $skip;
}

/**
 * Extract implicit titles derived from field_name when title is not set
 *
 * @param string $content file contents with Unix line endings
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_implicit_titles($content, $relative_path, $pot, &$entries) {
	// collect field indices that have an explicit title
	$has_title = [];
	if (preg_match_all(
		'/'.zz_extract_fields_prefix().'\[\'title\'\]/',
		$content, $matches
	)) {
		$has_title = array_flip($matches[1]);
	}

	// collect field_name assignments
	if (!preg_match_all(
		'/'.zz_extract_fields_prefix().'\[\'field_name\'\]\s*=\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/',
		$content, $matches, PREG_OFFSET_CAPTURE
	)) return;

	foreach ($matches[1] as $index => $field_index_match) {
		$field_index = $field_index_match[0];
		if (isset($has_title[$field_index])) continue;

		$quoted = $matches[2][$index][0];
		$field_name = zz_extract_string_at($content, $matches[2][$index][1]);
		if ($field_name === null OR $field_name === '') continue;

		$title = zz_field_title_extract($field_name);
		if ($title === '') continue;

		$reference = sprintf(
			'%s:%d', $relative_path,
			wrap_extract_line_number($content, $matches[2][$index][1])
		);
		wrap_extract_add($entries, $title, $reference, $pot);
	}
}

/**
 * Extract values of a translatable $zz key, nested keys included
 *
 * key notation as in zz.cfg: title, list[batch_function][][title], details[n][title]
 * an empty part [] stands for a list element: its index may be empty,
 * a number, a string or a variable; if the element is assigned as an array
 * literal, the value of the remaining key inside the literal is extracted
 * a part n stands for a numeric index or a variable, as in $zz['details'][1]
 * the same keys are also matched under $zz['if'][n] and $zz['unless'][n]
 *
 * @param string $content file contents with Unix line endings
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param string $key key name from zz.cfg
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_zz_key($content, $relative_path, $pot, $key, &$entries) {
	$parts = zz_extract_zz_key_parts($key);
	$list_index = array_search('', $parts, true);
	$zz_prefix = '\$zz'.zz_extract_condition_suffix();
	if ($list_index === false) {
		$pattern = '/'.$zz_prefix.zz_extract_zz_key_regex($parts).'\s*=\s*/';
		zz_extract_zz_key_assignments($content, $relative_path, $pot, $key, $pattern, $entries);
		return;
	}

	$prefix = zz_extract_zz_key_regex(array_slice($parts, 0, $list_index));
	$subkeys = array_slice($parts, $list_index + 1);
	$element = '\[(?:\d*|\'[^\']*\'|"[^"]*"|\$\w+)\]';

	// $zz['key'][n]['subkey'] = 'value';
	$pattern = '/'.$zz_prefix.$prefix.$element.zz_extract_zz_key_regex($subkeys).'\s*=\s*/';
	zz_extract_zz_key_assignments($content, $relative_path, $pot, $key, $pattern, $entries);

	// $zz['key'][] = ['subkey' => 'value'];
	if (count($subkeys) !== 1) return;
	$pattern = '/'.$zz_prefix.$prefix.$element.'\s*=\s*(?=\[)/';
	if (!preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) return;
	foreach ($matches[0] as $match) {
		$value_offset = $match[1] + strlen($match[0]);
		zz_extract_array_key_value(
			$content, $value_offset, $relative_path, $pot, $key, reset($subkeys), $entries
		);
	}
}

/**
 * Split a key in zz.cfg notation into its parts
 *
 * @param string $key e. g. list[batch_function][][title]
 * @return array e. g. ['list', 'batch_function', '', 'title']
 */
function zz_extract_zz_key_parts($key) {
	$pos = strpos($key, '[');
	if ($pos === false) return [$key];
	$parts = [substr($key, 0, $pos)];
	preg_match_all('/\[([^\]]*)\]/', substr($key, $pos), $matches);
	return array_merge($parts, $matches[1]);
}

/**
 * Regex fragment for array access with given key parts
 *
 * @param array $parts
 * @return string e. g. \['list'\]\['batch_function'\]
 */
function zz_extract_zz_key_regex($parts) {
	$regex = '';
	foreach ($parts as $part) {
		if ($part === 'n') {
			$regex .= '\[(\d+|\$\w+)\]';
			continue;
		}
		$regex .= '\[\''.preg_quote($part, '/').'\'\]';
	}
	return $regex;
}

/**
 * Optional regex for if/unless keys before a translatable key
 *
 * Conditions merge into the parent $zz or field, so
 * $zz['if'][2]['details'][1]['title'] and $zz['fields'][7]['if'][71]['title']
 * are translatable the same way as the unconditioned keys.
 * Condition indices may be numbers, variables, or quoted names such as 'add'.
 *
 * @return string
 */
function zz_extract_condition_suffix() {
	return '(?:\[\'(?:if|unless)\'\]\[(?:\d+|\$\w+|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\])?';
}

/**
 * Extract the RHS of all assignments matching a pattern
 *
 * @param string $content file contents
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param string $key the key name (for warnings)
 * @param string $pattern regex ending before the value
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_zz_key_assignments($content, $relative_path, $pot, $key, $pattern, &$entries) {
	if (!preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) return;
	foreach ($matches[0] as $match) {
		$value_offset = $match[1] + strlen($match[0]);
		zz_extract_assignment_value(
			$content, $value_offset, $relative_path, $pot, $key,
			false, $entries
		);
	}
}

/**
 * Extract the value of one key from an array literal
 *
 * ['title' => 'Create download link', 'function' => '…']
 *
 * @param string $content file contents
 * @param int $offset byte offset of opening [
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param string $key the key name from zz.cfg (for warnings)
 * @param string $array_key key inside the array literal
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_array_key_value($content, $offset, $relative_path, $pot, $key, $array_key, &$entries) {
	$length = strlen($content);
	$pos = $offset + 1;

	while ($pos < $length) {
		if (preg_match('/\G\s*/', $content, $ws, 0, $pos))
			$pos += strlen($ws[0]);
		if ($pos >= $length) return;
		if ($content[$pos] === ']') return;
		if ($content[$pos] === ',') {
			$pos++;
			continue;
		}
		if (preg_match('/\G(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*=>\s*/', $content, $matches, 0, $pos)) {
			$found = zz_extract_string_at($content, $pos) === $array_key;
			$pos += strlen($matches[0]);
			if ($found) {
				zz_extract_assignment_value(
					$content, $pos, $relative_path, $pot, $key, false, $entries
				);
				return;
			}
		}
		$pos = zz_extract_skip_element($content, $pos);
	}
}

/**
 * Extract translatable value(s) from the RHS of an assignment
 *
 * Handles: string literals, array of strings (['a', 'b']),
 * wrap_text() sentence lists ([['a', params], ['b']]),
 * null-coalescing fallbacks ($var ?? 'literal').
 * Skips: function calls, variables without a string fallback, booleans, integers.
 * Flags wrap_text() usage for manual review.
 *
 * @param string $content file contents
 * @param int $offset byte offset of the value (after = )
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param string $key the field key name (for warnings)
 * @param bool $is_array_push true if assignment was ['key'][] =
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_assignment_value($content, $offset, $relative_path, $pot, $key, $is_array_push, &$entries) {
	if (preg_match('/\G\s*/', $content, $ws, 0, $offset))
		$offset += strlen($ws[0]);
	if ($offset >= strlen($content)) return;

	$char = $content[$offset];

	// $var ?? 'literal' — the fallback string is translatable
	if ($char === '$') {
		zz_extract_null_coalesce_fallback(
			$content, $offset, $relative_path, $pot, $entries
		);
		return;
	}

	// skip booleans, integers, null
	if (preg_match('/\G(true|false|null|TRUE|FALSE|NULL)\b/', $content, $m, 0, $offset)) return;
	if (preg_match('/\G\d/', $content, $m, 0, $offset)) return;

	// skip function calls (wrap_text is already caught by the PHP handler)
	if (preg_match('/\G[a-zA-Z_]\w*\s*\(/', $content, $m, 0, $offset)) {
		if (preg_match('/\Gwrap_text\s*\(/', $content, $m, 0, $offset))
			zz_extract_warn_wrap_text($relative_path, $key, $content, $offset);
		return;
	}

	// wrap_text-style array: ['msgid', ['context' => '...']]
	if ($char === '[') {
		$text_array = wrap_extract_text_array($content, $offset);
		if ($text_array) {
			$reference = sprintf(
				'%s:%d', $relative_path,
				wrap_extract_line_number($content, $text_array['offset'])
			);
			wrap_extract_add($entries, $text_array['msgid'], $reference, $pot, $text_array['context']);
			return;
		}
		// sentence list: [['msgid', params], ['msgid']]
		if (preg_match('/\G\[\s*\[/', $content, $m, 0, $offset)) {
			foreach (wrap_extract_text_tuples($content, $offset) as $tuple) {
				$reference = sprintf(
					'%s:%d', $relative_path,
					wrap_extract_line_number($content, $tuple['offset'])
				);
				wrap_extract_add($entries, $tuple['msgid'], $reference, $pot, $tuple['context']);
			}
			return;
		}
		// plain array literal: ['value1', 'value2']
		zz_extract_array_values($content, $offset, $relative_path, $pot, $key, $entries);
		return;
	}

	// string literal
	if ($char === '\'' OR $char === '"') {
		$msgid = zz_extract_string_at($content, $offset);
		if ($msgid === null OR $msgid === '') return;
		$reference = sprintf(
			'%s:%d', $relative_path,
			wrap_extract_line_number($content, $offset)
		);
		wrap_extract_add($entries, $msgid, $reference, $pot);
	}
}

/**
 * Extract a string literal used as a null-coalescing fallback
 *
 * $zz['title'] = $texts['list-title'] ?? 'Registrations';
 * Walks $var ?? $other ?? 'literal' until the string. Stops when the
 * fallback is not a variable or a string (function call, boolean, integer).
 *
 * @param string $content file contents
 * @param int $offset byte offset of the value (the $)
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_null_coalesce_fallback($content, $offset, $relative_path, $pot, &$entries) {
	$pos = $offset;
	$length = strlen($content);

	while (true) {
		if (!preg_match(
			'/\G\s*\$[a-zA-Z_][a-zA-Z0-9_]*(?:\[[^\]]+\])*/',
			$content,
			$variable,
			0,
			$pos
		)) return;

		$pos += strlen($variable[0]);
		if (!preg_match('/\G\s*\?\?/', $content, $match, 0, $pos)) return;

		$pos += strlen($match[0]);
		if (preg_match('/\G\s*/', $content, $ws, 0, $pos))
			$pos += strlen($ws[0]);
		if ($pos >= $length) return;

		$char = $content[$pos];
		if ($char === '\'' OR $char === '"') break;
		if ($char !== '$') return;
	}

	$msgid = zz_extract_string_at($content, $pos);
	if ($msgid === null OR $msgid === '') return;

	$reference = sprintf(
		'%s:%d', $relative_path,
		wrap_extract_line_number($content, $pos)
	);
	wrap_extract_add($entries, $msgid, $reference, $pot);
}

/**
 * Extract translatable strings from an array literal assignment
 *
 * @param string $content file contents
 * @param int $offset byte offset of opening [
 * @param string $relative_path path relative to package folder
 * @param string $pot translate_pot suffix
 * @param string $key the field key name
 * @param array $entries collected entries (by reference)
 * @return void
 */
function zz_extract_array_values($content, $offset, $relative_path, $pot, $key, &$entries) {
	$length = strlen($content);
	$pos = $offset + 1;

	while ($pos < $length) {
		if (preg_match('/\G\s*/', $content, $ws, 0, $pos))
			$pos += strlen($ws[0]);
		if ($pos >= $length) break;
		if ($content[$pos] === ']') break;
		if ($content[$pos] === ',') {
			$pos++;
			continue;
		}

		// skip keys in key => value pairs
		if (preg_match('/\G(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|[a-zA-Z_]\w*|\d+)\s*=>/', $content, $m, 0, $pos)) {
			$pos += strlen($m[0]);
			if (preg_match('/\G\s*/', $content, $ws, 0, $pos))
				$pos += strlen($ws[0]);
		}

		if ($pos >= $length) break;
		$char = $content[$pos];

		if ($char === '\'' OR $char === '"') {
			$msgid = zz_extract_string_at($content, $pos);
			if ($msgid !== null AND $msgid !== '') {
				$reference = sprintf(
					'%s:%d', $relative_path,
					wrap_extract_line_number($content, $pos)
				);
				wrap_extract_add($entries, $msgid, $reference, $pot);
			}
			// advance past the string
			if ($char === '\'')
				preg_match('/\G\'(?:[^\'\\\\]|\\\\.)*\'/', $content, $m, 0, $pos);
			else
				preg_match('/\G"(?:[^"\\\\]|\\\\.)*"/', $content, $m, 0, $pos);
			$pos += strlen($m[0] ?? '');
		} else {
			// skip non-string element (variable, function call, etc.)
			$pos = zz_extract_skip_element($content, $pos);
		}
	}
}

/**
 * Parse a quoted string literal at a byte offset and return its value
 *
 * @param string $content file contents
 * @param int $offset byte offset of the opening quote
 * @return string|null decoded string value, or null if not parseable
 */
function zz_extract_string_at($content, $offset) {
	$char = $content[$offset];
	if ($char === '\'') {
		if (!preg_match('/\G\'((?:[^\'\\\\]|\\\\.)*)\'/', $content, $m, 0, $offset))
			return null;
		return str_replace(["\\\\", "\\'"], ['\\', "'"], $m[1]);
	}
	if ($char === '"') {
		if (!preg_match('/\G"((?:[^"\\\\]|\\\\.)*)"/', $content, $m, 0, $offset))
			return null;
		return stripcslashes($m[1]);
	}
	return null;
}

/**
 * Skip a non-string array element (advances past commas and brackets)
 *
 * @param string $content file contents
 * @param int $offset current byte position
 * @return int byte offset after the element
 */
function zz_extract_skip_element($content, $offset) {
	$length = strlen($content);
	$pos = $offset;
	$depth = 0;

	while ($pos < $length) {
		$char = $content[$pos];
		if ($char === '\'' OR $char === '"') {
			if ($char === '\'')
				preg_match('/\G\'(?:[^\'\\\\]|\\\\.)*\'/', $content, $m, 0, $pos);
			else
				preg_match('/\G"(?:[^"\\\\]|\\\\.)*"/', $content, $m, 0, $pos);
			$pos += strlen($m[0] ?? 1);
			continue;
		}
		if ($char === '[' OR $char === '(') {
			$depth++;
			$pos++;
			continue;
		}
		if ($char === ']' OR $char === ')') {
			if ($depth > 0) {
				$depth--;
				$pos++;
				continue;
			}
			return $pos;
		}
		if ($char === ',' AND $depth === 0) return $pos;
		$pos++;
	}
	return $pos;
}

/**
 * Log a warning when a translatable key uses wrap_text() in definition
 *
 * @param string $relative_path path relative to package folder
 * @param string $key the field key name
 * @param string $content file contents
 * @param int $offset byte offset of the wrap_text call
 * @return void
 */
function zz_extract_warn_wrap_text($relative_path, $key, $content, $offset) {
	$line = wrap_extract_line_number($content, $offset);
	wrap_extract_warning(
		$relative_path, $line,
		wrap_text('translatable key "%s" uses wrap_text()', ['values' => $key])
	);
}

/**
 * Translatable $zz['fields'][n] keys from zz-fields.cfg
 *
 * @return array list of key names with translate = 1
 */
function zz_extract_translatable_field_keys() {
	static $keys = null;
	if ($keys !== null) return $keys;

	$keys = [];
	$cfg_files = wrap_collect_files('configuration/zz-fields.cfg', 'zzform');
	if (!$cfg_files) return $keys;
	$cfg_file = reset($cfg_files);

	$content = file_get_contents($cfg_file);
	$keys = zz_extract_cfg_translate_keys($content);
	return $keys;
}

/**
 * Translatable $zz top-level keys from zz.cfg
 *
 * @return array list of key names with translate = 1
 */
function zz_extract_translatable_zz_keys() {
	static $keys = null;
	if ($keys !== null) return $keys;

	$keys = [];
	$cfg_files = wrap_collect_files('configuration/zz.cfg', 'zzform');
	if (!$cfg_files) return $keys;
	$cfg_file = reset($cfg_files);
	
	$content = file_get_contents($cfg_file);
	$keys = zz_extract_cfg_translate_keys($content);
	return $keys;
}

/**
 * Parse a .cfg file to find section names with translate = 1
 *
 * @param string $content .cfg file contents
 * @return array list of key names (section headers without brackets/quotes)
 */
function zz_extract_cfg_translate_keys($content) {
	$keys = [];
	$current_section = null;

	foreach (explode("\n", $content) as $line) {
		$line = trim($line);
		if ($line === '' OR $line[0] === ';') continue;

		if (preg_match('/^\["?(.+?)"?\]$/', $line, $match)) {
			$current_section = $match[1];
			continue;
		}
		if ($current_section === null) continue;

		if (preg_match('/^translate\s*=\s*1\s*$/', $line)) {
			$keys[] = $current_section;
			$current_section = null;
		}
	}
	return $keys;
}

/**
 * Regex fragment for $zz['fields'][…] with optional subtable path
 *
 * Matches numeric indices (table definitions) and loop variables such as $no
 * (form scripts). Optional ['fields'][n] covers subtable field assignments.
 * Also matches $zz['fielddefs'][$i][n] per-record field overrides, and $field,
 * the shortcut for $zz['fields'][$no] in zzform_field scripts.
 * Capture group 1: field index (digits or variable name including $). Empty
 * when the assignment uses $field. Branch reset keeps that group number for
 * both fields and fielddefs.
 *
 * @return string
 */
function zz_extract_fields_prefix() {
	return '(?|\$zz\[\'fields\'\]\[(\d+|\$\w+)\](?:\[\'fields\'\]\[\d+\])?|\$zz\[\'fielddefs\'\]\[(?:\d+|\$\w+)\]\[(\d+|\$\w+)\]|\$field)';
}
