<?php

/**
 * Usuwa syntetyczne projekty testowe (nazwa zaczyna się od prefiksu) wraz z plikami w storage.
 * Użycie: wp eval-file tests/brainstormer/cleanup_test_projects.php <prefiks, np. TEST-S03>
 */

use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Support\Tables;
global $wpdb;
$prefix = $args[0] ?? '';
if (! str_starts_with($prefix, 'TEST-')) {
	WP_CLI::error('Prefiks musi zaczynać się od TEST-.');
}
$projects = $wpdb->get_results($wpdb->prepare('SELECT id, uuid FROM ' . Tables::name('projects') . ' WHERE name LIKE %s', $wpdb->esc_like($prefix) . '%'), ARRAY_A);
foreach ($projects as $p) {
	foreach ($wpdb->get_col($wpdb->prepare('SELECT storage_key FROM ' . Tables::name('source_versions') . ' WHERE project_id = %d', $p['id'])) as $key) {
		SourceStorage::delete($key);
	}
	foreach ($wpdb->get_col($wpdb->prepare('SELECT storage_key FROM ' . Tables::name('assets') . ' WHERE project_id = %d', $p['id'])) as $key) {
		SourceStorage::delete($key);
	}
	foreach ($wpdb->get_col($wpdb->prepare('SELECT storage_key FROM ' . Tables::name('exports') . ' WHERE project_id = %d AND storage_key IS NOT NULL', $p['id'])) as $key) {
		$file = \App\Brainstormer\Export\ExportService::path($key);
		if ($file) { chmod($file, 0600); unlink($file); }
	}
	$edir = SourceStorage::root() . '/exports/' . $p['uuid'];
	if (is_dir($edir) && count(scandir($edir)) === 2) { rmdir($edir); }
	$dir = SourceStorage::root() . '/projects/' . $p['uuid'];
	if (is_dir($dir) && count(scandir($dir)) === 2) { rmdir($dir); }
	foreach ($wpdb->get_col($wpdb->prepare('SELECT id FROM ' . Tables::name('knowledge_snapshots') . ' WHERE project_id = %d', $p['id'])) as $sid) {
		$wpdb->delete(Tables::name('knowledge_snapshot_items'), ['snapshot_id' => (int) $sid]);
	}
	foreach (['discovery_sessions', 'live_presence', 'answer_notes', 'workshop_notes', 'chat_messages', 'discovery_sections', 'discovery_questions', 'discovery_question_versions', 'discovery_answers', 'discovery_exports', 'figjam_bindings', 'figjam_node_map', 'figjam_batches', 'synthesis_runs', 'synthesis_proposals', 'strategy_documents', 'document_revisions', 'generation_runs', 'generation_proposals', 'ai_calls', 'knowledge_items', 'knowledge_revisions', 'knowledge_source_refs', 'knowledge_pending_edits', 'knowledge_snapshots', 'knowledge_conflicts', 'knowledge_dependencies', 'knowledge_change_events', 'stale_marks',
		'source_chunks', 'source_versions', 'sources', 'source_references', 'project_notes', 'project_members', 'jobs', 'activity_events', 'assets', 'project_themes', 'exports'] as $t) {
		$wpdb->delete(Tables::name($t), ['project_id' => (int) $p['id']]);
	}
	$wpdb->delete(Tables::name('projects'), ['id' => (int) $p['id']]);
}
WP_CLI::success('Usunięto projektów testowych: ' . count($projects));
