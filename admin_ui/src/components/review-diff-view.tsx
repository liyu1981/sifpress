import { ChevronsUpDown, Redo2, Undo2 } from 'lucide-react';
import { type ReactNode, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { addedFor, type ChangeEdits, type DiffBlock } from '@/lib/diff/blocks';
import { wordDiff, type WordDiffPair } from '@/lib/diff/words';
import { cn } from '@/lib/utils';

const CONTEXT_LINES = 4;

type ChangeType = 'added' | 'removed' | 'changed';

interface LineRow {
  kind: 'line';
  key: string;
  leftNo: number | null;
  leftText: string;
  rightNo: number | null;
  rightText: string;
  changeId?: string;
  changeType?: ChangeType;
  changeIndex?: number;
  showToggle?: boolean;
  segments?: WordDiffPair;
}

interface CollapsedRow {
  kind: 'collapsed';
  key: string;
  contextId: string;
  hidden: number;
}

type Row = LineRow | CollapsedRow;

function contextRow(leftNo: number, rightNo: number, text: string): LineRow {
  return {
    kind: 'line',
    key: `ctx-${leftNo}`,
    leftNo,
    rightNo,
    leftText: text,
    rightText: text,
  };
}

function buildRows(
  blocks: DiffBlock[],
  expanded: ReadonlySet<string>,
  edited: ChangeEdits,
  firstLineNo = 1,
): Row[] {
  const rows: Row[] = [];
  let leftNo = firstLineNo;
  let rightNo = firstLineNo;
  let contextIndex = 0;

  for (const block of blocks) {
    if (block.kind === 'context') {
      const contextId = `ctx${contextIndex++}`;
      const { lines } = block;
      const hidden = lines.length - CONTEXT_LINES * 2;

      if (hidden > 0 && !expanded.has(contextId)) {
        for (let i = 0; i < CONTEXT_LINES; i++) {
          rows.push(contextRow(leftNo++, rightNo++, lines[i]));
        }
        rows.push({ kind: 'collapsed', key: contextId, contextId, hidden });
        for (let i = lines.length - CONTEXT_LINES; i < lines.length; i++) {
          rows.push(contextRow(leftNo++, rightNo++, lines[i]));
        }
      } else {
        for (const line of lines) {
          rows.push(contextRow(leftNo++, rightNo++, line));
        }
      }
      continue;
    }

    const added = addedFor(block, edited);
    const count = Math.max(block.removed.length, added.length);
    const changeType: ChangeType =
      block.removed.length > 0 && added.length > 0
        ? 'changed'
        : block.removed.length > 0
          ? 'removed'
          : 'added';

    for (let i = 0; i < count; i++) {
      const hasLeft = i < block.removed.length;
      const hasRight = i < added.length;

      rows.push({
        kind: 'line',
        key: `${block.id}-${i}`,
        leftNo: hasLeft ? leftNo++ : null,
        leftText: hasLeft ? block.removed[i] : '',
        rightNo: hasRight ? rightNo++ : null,
        rightText: hasRight ? added[i] : '',
        changeId: block.id,
        changeType,
        changeIndex: hasRight ? i : undefined,
        showToggle: i === 0,
        segments:
          hasLeft && hasRight ? (wordDiff(block.removed[i], added[i]) ?? undefined) : undefined,
      });
    }
  }

  return rows;
}

function EditableLine({
  value,
  onChange,
  ariaLabel,
  onBlur,
  autoFocus = false,
}: {
  value: string;
  onChange: (next: string) => void;
  ariaLabel: string;
  onBlur?: () => void;
  autoFocus?: boolean;
}) {
  const ref = useRef<HTMLTextAreaElement>(null);

  useLayoutEffect(() => {
    const el = ref.current;
    if (el === null) {
      return;
    }
    el.style.height = 'auto';
    el.style.height = `${el.scrollHeight}px`;
  }, [value]);

  return (
    <textarea
      ref={ref}
      value={value}
      rows={1}
      spellCheck={false}
      autoComplete="off"
      autoFocus={autoFocus}
      aria-label={ariaLabel}
      onBlur={onBlur}
      onChange={event => onChange(event.target.value.replace(/[\r\n]+/g, ' '))}
      onKeyDown={event => {
        if (event.key === 'Enter' || event.key === 'Escape') {
          event.preventDefault();
          event.currentTarget.blur();
        }
      }}
      className="m-0 block min-w-0 flex-1 resize-none overflow-hidden rounded-sm border-0 bg-transparent p-0 font-mono text-xs leading-5 break-words whitespace-pre-wrap text-inherit outline-none transition-colors hover:bg-primary/10 focus-visible:bg-primary/15"
    />
  );
}

function renderSegments(
  text: string,
  segments: WordDiffPair | undefined,
  side: 'left' | 'right',
  tone: 'context' | 'removed' | 'added',
): ReactNode {
  if (text === '') {
    return '\u00a0';
  }

  if (segments === undefined) {
    return text;
  }

  const parts = side === 'left' ? segments.left : segments.right;

  if (parts.length === 0) {
    return text;
  }

  return parts.map((part, index) =>
    part.changed ? (
      <mark
        key={index}
        className={cn(
          'rounded-[2px] text-inherit',
          tone === 'removed' ? 'bg-red-500/30' : 'bg-emerald-500/30',
        )}
      >
        {part.text}
      </mark>
    ) : (
      <span key={index}>{part.text}</span>
    ),
  );
}

interface DiffLineCellProps {
  side: 'left' | 'right';
  lineNo: number | null;
  text: string;
  tone: 'context' | 'removed' | 'added';
  reverted: boolean;
  segments?: WordDiffPair;
  editable?: boolean;
  editing?: boolean;
  onStartEdit?: () => void;
  onStopEdit?: () => void;
  onChange?: (next: string) => void;
  ariaLabel?: string;
}

function DiffLineCell({
  side,
  lineNo,
  text,
  tone,
  reverted,
  segments,
  editable = false,
  editing = false,
  onStartEdit,
  onStopEdit,
  onChange,
  ariaLabel = '',
}: DiffLineCellProps) {
  const activeSegments = reverted ? undefined : segments;

  return (
    <div
      className={cn(
        'flex min-w-0 items-start gap-2 px-2',
        side === 'right' && 'border-l border-border/50',
        tone === 'removed' && 'bg-red-500/10 text-red-700 dark:text-red-400',
        tone === 'added' && 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
        reverted && 'opacity-45',
      )}
    >
      <span className="w-9 shrink-0 select-none text-right font-mono text-[10px] leading-5 text-muted-foreground/50 tabular-nums">
        {lineNo ?? ''}
      </span>
      {editable && editing && onChange !== undefined ? (
        <EditableLine
          value={text}
          onChange={onChange}
          ariaLabel={ariaLabel}
          onBlur={onStopEdit}
          autoFocus
        />
      ) : editable && onStartEdit !== undefined ? (
        <button
          type="button"
          onFocus={onStartEdit}
          onClick={onStartEdit}
          aria-label={ariaLabel}
          className="m-0 min-w-0 flex-1 cursor-text rounded-sm border-0 bg-transparent p-0 text-left font-mono text-xs leading-5 break-words whitespace-pre-wrap text-inherit outline-none transition-colors hover:bg-primary/10 focus-visible:bg-primary/15"
        >
          {renderSegments(text, activeSegments, side, tone)}
        </button>
      ) : (
        <span
          className={cn(
            'min-w-0 flex-1 font-mono text-xs leading-5 break-words whitespace-pre-wrap',
            reverted && tone === 'added' && 'line-through',
          )}
        >
          {renderSegments(text, activeSegments, side, tone)}
        </span>
      )}
    </div>
  );
}

const NO_REVERTS: ReadonlySet<string> = new Set();
const NO_EDITS: ChangeEdits = new Map();
const CONTEXT_BAND_LINES = 4;

function ContextBand({
  lines,
  startLine,
  direction,
  expanded,
  onExpand,
}: {
  lines: readonly string[];
  startLine: number;
  direction: 'above' | 'below';
  expanded: boolean;
  onExpand: () => void;
}) {
  const { t } = useTranslation();
  if (lines.length === 0) {
    return null;
  }
  const hidden = Math.max(0, lines.length - CONTEXT_BAND_LINES);
  const clamped = hidden > 0 && !expanded;
  const shown = clamped
    ? direction === 'above'
      ? lines.slice(lines.length - CONTEXT_BAND_LINES)
      : lines.slice(0, CONTEXT_BAND_LINES)
    : lines;
  const firstIndex = clamped && direction === 'above' ? lines.length - CONTEXT_BAND_LINES : 0;

  return (
    <div className="text-muted-foreground/60">
      {clamped && direction === 'above' && (
        <div className="grid grid-cols-2">
          <button
            type="button"
            onClick={onExpand}
            className="flex w-full items-center justify-center gap-1 bg-muted/40 py-0.5 text-[10px] text-muted-foreground transition-colors hover:bg-muted"
          >
            <ChevronsUpDown className="size-3" />
            {t('editor.reviewContextAbove', { count: hidden })}
          </button>
          <div className="border-l border-border/50 bg-muted/20" />
        </div>
      )}
      {shown.map((line, index) => (
        <div key={`${direction}-${firstIndex + index}`} className="grid grid-cols-2">
          <div className="flex min-w-0 items-start gap-1.5 bg-muted/20 px-1.5 sm:gap-2 sm:px-2">
            <span className="w-7 shrink-0 select-none text-right font-mono text-[10px] leading-5 text-muted-foreground/40 tabular-nums sm:w-9">
              {startLine + firstIndex + index}
            </span>
            <span className="min-w-0 flex-1 font-mono text-xs leading-5 break-words whitespace-pre-wrap">
              {line === '' ? '\u00a0' : line}
            </span>
          </div>
          <div className="border-l border-border/50" />
        </div>
      ))}
      {clamped && direction === 'below' && (
        <div className="grid grid-cols-2">
          <button
            type="button"
            onClick={onExpand}
            className="flex w-full items-center justify-center gap-1 bg-muted/40 py-0.5 text-[10px] text-muted-foreground transition-colors hover:bg-muted"
          >
            <ChevronsUpDown className="size-3" />
            {t('editor.reviewContextBelow', { count: hidden })}
          </button>
          <div className="border-l border-border/50 bg-muted/20" />
        </div>
      )}
    </div>
  );
}

export interface ReviewDiffViewProps {
  blocks: DiffBlock[];
  reverted?: ReadonlySet<string>;
  edited?: ChangeEdits;
  /** Read-only rendering (e.g. revision history): no editing or revert buttons. */
  readOnly?: boolean;
  onToggle?: (id: string) => void;
  onEdit?: (blockId: string, lineIndex: number, text: string) => void;
  /** Unchanged document lines before/after a selection revision (display only). */
  contextBefore?: readonly string[];
  contextAfter?: readonly string[];
  /** 1-based document line number of the diff's first line. */
  firstLineNo?: number;
  /** 1-based document line number of the first trailing context line. */
  afterContextStartLine?: number;
}

export function ReviewDiffView({
  blocks,
  reverted = NO_REVERTS,
  edited = NO_EDITS,
  readOnly = false,
  onToggle,
  onEdit,
  contextBefore,
  contextAfter,
  firstLineNo,
  afterContextStartLine,
}: ReviewDiffViewProps) {
  const { t } = useTranslation();
  const [expanded, setExpanded] = useState<Set<string>>(new Set());
  const [editingKey, setEditingKey] = useState<string | null>(null);
  const rows = useMemo(
    () => buildRows(blocks, expanded, edited, firstLineNo),
    [blocks, expanded, edited, firstLineNo],
  );

  useEffect(() => {
    setEditingKey(null);
  }, [blocks]);

  const hasSelectionContext = contextBefore !== undefined || contextAfter !== undefined;
  const changeCount = useMemo(
    () => blocks.filter(block => block.kind === 'change').length,
    [blocks],
  );
  const aboveStart = (firstLineNo ?? 1) - (contextBefore?.length ?? 0);
  const belowStart = afterContextStartLine ?? firstLineNo ?? 1;

  const expand = (contextId: string) =>
    setExpanded(prev => {
      const next = new Set(prev);
      next.add(contextId);
      return next;
    });

  const handleToggle = (id: string) => {
    setEditingKey(null);
    onToggle?.(id);
  };

  return (
    <div className="font-mono text-xs">
      {contextBefore !== undefined && (
        <ContextBand
          lines={contextBefore}
          startLine={aboveStart}
          direction="above"
          expanded={expanded.has('selection-above')}
          onExpand={() => expand('selection-above')}
        />
      )}
      {hasSelectionContext && (
        <div className="border-y border-border/50 bg-primary/5 px-2 py-0.5 text-center text-[10px] font-medium tracking-wider text-muted-foreground uppercase">
          {t('editor.reviewSelectionRegion', { count: changeCount })}
        </div>
      )}
      {rows.map(row => {
        if (row.kind === 'collapsed') {
          return (
            <button
              key={row.key}
              type="button"
              onClick={() => expand(row.contextId)}
              className="flex w-full items-center justify-center gap-1 bg-muted/60 py-0.5 text-[10px] text-muted-foreground transition-colors hover:bg-muted"
            >
              <ChevronsUpDown className="size-3" />
              {t('editor.reviewExpandContext', { count: row.hidden })}
            </button>
          );
        }

        const isReverted = row.changeId !== undefined && reverted.has(row.changeId);
        const leftTone =
          row.changeType === 'removed' || row.changeType === 'changed' ? 'removed' : 'context';
        const rightTone =
          row.changeType === 'added' || row.changeType === 'changed' ? 'added' : 'context';
        const canEdit =
          !readOnly &&
          onEdit !== undefined &&
          row.changeId !== undefined &&
          row.changeIndex !== undefined &&
          !isReverted;

        return (
          <div key={row.key} className="relative grid grid-cols-2">
            <DiffLineCell
              side="left"
              lineNo={row.leftNo}
              text={row.leftText}
              tone={leftTone}
              reverted={isReverted}
              segments={row.segments}
            />
            <DiffLineCell
              side="right"
              lineNo={row.rightNo}
              text={row.rightText}
              tone={rightTone}
              reverted={isReverted}
              segments={row.segments}
              editable={canEdit}
              editing={editingKey === row.key}
              onStartEdit={canEdit ? () => setEditingKey(row.key) : undefined}
              onStopEdit={() => setEditingKey(current => (current === row.key ? null : current))}
              ariaLabel={t('editor.reviewEditLine')}
              onChange={
                canEdit
                  ? next => onEdit?.(row.changeId as string, row.changeIndex as number, next)
                  : undefined
              }
            />
            {!readOnly &&
              onToggle !== undefined &&
              row.showToggle &&
              row.changeId !== undefined && (
                <button
                  type="button"
                  onMouseDown={event => event.preventDefault()}
                  onClick={() => handleToggle(row.changeId as string)}
                  aria-label={
                    isReverted ? t('editor.reviewRestoreChange') : t('editor.reviewUndoChange')
                  }
                  title={
                    isReverted ? t('editor.reviewRestoreChange') : t('editor.reviewUndoChange')
                  }
                  className={cn(
                    'absolute top-0.5 left-1/2 z-10 flex size-5 -translate-x-1/2 items-center justify-center rounded-full border shadow-sm transition-colors',
                    isReverted
                      ? 'border-border bg-background text-muted-foreground hover:bg-muted'
                      : 'border-emerald-500/40 bg-background text-emerald-600 hover:bg-emerald-500/10 dark:text-emerald-400',
                  )}
                >
                  {isReverted ? <Redo2 className="size-3" /> : <Undo2 className="size-3" />}
                </button>
              )}
          </div>
        );
      })}
      {contextAfter !== undefined && (
        <ContextBand
          lines={contextAfter}
          startLine={belowStart}
          direction="below"
          expanded={expanded.has('selection-below')}
          onExpand={() => expand('selection-below')}
        />
      )}
    </div>
  );
}
