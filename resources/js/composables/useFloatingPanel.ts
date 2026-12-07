import { useElementSize, useWindowSize } from '@vueuse/core';
import { computed, onScopeDispose, ref } from 'vue';
import type { CSSProperties, Ref } from 'vue';

/** Where a floating panel sits: its left edge and its distance to the bottom. */
type Position = { left: number; bottom: number };

/**
 * A panel that floats over the page without blocking it and that the
 * person moves by dragging its header (`onPointerDown`). It is anchored by
 * its bottom edge, so content that unfolds grows upwards and the buttons
 * stay where the hand left them. The position is remembered between visits
 * (localStorage) and always clamped to the viewport, also when the window
 * or the panel change size; until the person moves it, it docks at the
 * bottom right of `anchor` (the chat), else of the window.
 *
 * Disabled (`enabled` false, phones) it returns no position: the panel lays
 * itself out as a bottom sheet.
 */
export function useFloatingPanel(options: {
    storageKey: string;
    panel: Ref<HTMLElement | null>;
    enabled: Ref<boolean>;
    /** The element to dock over until the person moves the panel. */
    anchor?: () => HTMLElement | null;
    /** Width assumed before the panel is measured (px). */
    width?: number;
    /** Space kept free to the edges of the window (px). */
    margin?: number;
}) {
    const margin = options.margin ?? 8;
    const { width: viewportWidth, height: viewportHeight } = useWindowSize();
    const { width: panelWidth, height: panelHeight } = useElementSize(
        options.panel,
        undefined,
        { box: 'border-box' },
    );

    const saved = ref<Position | null>(read());
    const dragging = ref(false);

    function read(): Position | null {
        try {
            const raw = window.localStorage.getItem(options.storageKey);
            const value = raw ? (JSON.parse(raw) as Partial<Position>) : null;

            return value &&
                Number.isFinite(value.left) &&
                Number.isFinite(value.bottom)
                ? { left: Number(value.left), bottom: Number(value.bottom) }
                : null;
        } catch {
            return null;
        }
    }

    function write(position: Position): void {
        try {
            window.localStorage.setItem(
                options.storageKey,
                JSON.stringify(position),
            );
        } catch {
            // Private mode or full storage: it only forgets the place.
        }
    }

    const size = computed(() => ({
        width:
            panelWidth.value > 0
                ? panelWidth.value
                : Math.min(options.width ?? 400, viewportWidth.value - margin),
        height: panelHeight.value,
    }));

    function docked(): Position {
        const rect = options.anchor?.()?.getBoundingClientRect();
        // A chat too narrow to read beside the panel: dock at the window's
        // right (over the details panel, when it is open) instead.
        const roomy = rect && rect.width >= size.value.width * 1.75;
        const right = roomy ? rect.right : viewportWidth.value;
        const bottom =
            rect && rect.height > 0 ? viewportHeight.value - rect.bottom : 0;

        return {
            left: right - size.value.width - 16,
            bottom: bottom + 16,
        };
    }

    function clamp(position: Position): Position {
        const maxLeft = viewportWidth.value - size.value.width - margin;
        const maxBottom = viewportHeight.value - size.value.height - margin;

        return {
            left: Math.round(
                Math.max(margin, Math.min(position.left, maxLeft)),
            ),
            bottom: Math.round(
                Math.max(margin, Math.min(position.bottom, maxBottom)),
            ),
        };
    }

    const position = computed(() => clamp(saved.value ?? docked()));

    const style = computed<CSSProperties>(() =>
        options.enabled.value
            ? {
                  left: `${position.value.left}px`,
                  bottom: `${position.value.bottom}px`,
              }
            : {},
    );

    let stop: (() => void) | null = null;

    /** Pointer down on the header: the panel follows until it is released. */
    function onPointerDown(event: PointerEvent): void {
        if (
            !options.enabled.value ||
            event.button !== 0 ||
            (event.target as HTMLElement | null)?.closest('button, a, input')
        ) {
            return;
        }

        event.preventDefault();
        const start = { x: event.clientX, y: event.clientY };
        const origin = position.value;
        dragging.value = true;

        const move = (next: PointerEvent): void => {
            saved.value = clamp({
                left: origin.left + next.clientX - start.x,
                bottom: origin.bottom - (next.clientY - start.y),
            });
        };
        const end = (): void => {
            stop?.();

            if (saved.value) {
                write(saved.value);
            }
        };

        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', end);
        window.addEventListener('pointercancel', end);
        stop = () => {
            dragging.value = false;
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', end);
            window.removeEventListener('pointercancel', end);
            stop = null;
        };
    }

    onScopeDispose(() => stop?.());

    return { style, dragging, onPointerDown };
}
