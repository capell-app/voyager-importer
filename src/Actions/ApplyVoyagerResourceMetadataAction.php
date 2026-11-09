<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Illuminate\Support\Str;
use stdClass;

/**
 * Applies Voyager BREAD row metadata (labels, visibility, belongsTo relationships) to the
 * source of a generated Filament resource. Anything it cannot place is returned for review.
 */
final class ApplyVoyagerResourceMetadataAction
{
    private const string COMPONENTS = 'TextColumn|IconColumn|ImageColumn|TextInput|Select|Textarea|Toggle|DatePicker|DateTimePicker|TimePicker|FileUpload|RichEditor|MarkdownEditor|Checkbox|ColorPicker|KeyValue|TagsInput';

    /**
     * @param  iterable<stdClass>  $rows  data_rows records: field, type, display_name, browse, read, edit, add, details
     * @return array{source: string, applied: int, unapplied: list<string>}
     */
    public function handle(string $source, iterable $rows): array
    {
        $applied = 0;
        $unapplied = [];
        $ordered = collect(is_array($rows) ? $rows : iterator_to_array($rows, false))->sortBy(static fn (stdClass $row): int => $row->type === 'relationship' ? 0 : 1)->values();

        foreach ($ordered as $row) {
            $field = (string) ($row->field ?? '');
            if ($row->type === 'relationship') {
                $outcome = $this->applyRelationship($source, $row);
                $source = $outcome['source'];
                $outcome['applied'] ? $applied++ : $unapplied[] = $field;

                continue;
            }

            $outcome = $this->applyField($source, $row);
            $source = $outcome['source'];
            $outcome['applied'] ? $applied++ : $unapplied[] = $field;
        }

        return ['source' => $source, 'applied' => $applied, 'unapplied' => $unapplied];
    }

    /** @return array{source: string, applied: bool} */
    private function applyField(string $source, stdClass $row): array
    {
        $field = (string) $row->field;
        $pattern = '/(?<class>' . self::COMPONENTS . ')::make\(\'' . preg_quote($field, '/') . '\'\)/';
        $changed = false;

        $source = (string) preg_replace_callback($pattern, function (array $match) use ($row, &$changed): string {
            $changed = true;
            $isColumn = str_ends_with($match['class'], 'Column');
            $extra = '';
            $label = trim((string) ($row->display_name ?? ''));
            if ($label !== '') {
                $extra .= "\n->label('" . addcslashes($label, "'\\") . "')";
            }
            if ($isColumn && ! (bool) $row->browse) {
                $extra .= "\n->visible(false)";
            } elseif (! $isColumn) {
                $extra .= $this->formVisibility((bool) $row->add, (bool) $row->edit);
            }

            return $match[0] . $extra;
        }, $source, 2);

        return ['source' => $source, 'applied' => $changed];
    }

    private function formVisibility(bool $add, bool $edit): string
    {
        return match (true) {
            $add && $edit => '',
            ! $add && ! $edit => "\n->visible(false)",
            ! $add => "\n->hiddenOn('create')",
            default => "\n->hiddenOn('edit')",
        };
    }

    /** @return array{source: string, applied: bool} */
    private function applyRelationship(string $source, stdClass $row): array
    {
        $details = json_decode((string) ($row->details ?? ''), true);
        $column = is_array($details) && is_string($details['column'] ?? null) ? $details['column'] : '';
        // Relationship names follow the foreign-key convention, as Filament's generator does; the name is validated
        // because it is written into generated PHP.
        if (! is_array($details) || ($details['type'] ?? null) !== 'belongsTo'
            || preg_match('/^[a-z][a-z0-9_]*_id$/D', $column) !== 1) {
            return ['source' => $source, 'applied' => false];
        }
        $label = is_string($details['label'] ?? null) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $details['label']) === 1 ? $details['label'] : 'name';
        $relation = Str::camel(Str::beforeLast($column, '_id'));
        $make = "Select::make('" . $column . "')";
        $pattern = '/' . preg_quote($make, '/') . '(?<chain>(?:\s*->[A-Za-z]+\((?:[^()]|\([^()]*\))*\))*)/';
        $found = false;
        $source = (string) preg_replace_callback($pattern, function (array $match) use ($make, $relation, $label, &$found): string {
            $found = true;
            if (str_contains($match['chain'], '->relationship(')) {
                return $match[0];
            }

            return $make . "\n->relationship('" . $relation . "', '" . $label . "')" . $match['chain'];
        }, $source, 1);

        return ['source' => $source, 'applied' => $found];
    }
}
