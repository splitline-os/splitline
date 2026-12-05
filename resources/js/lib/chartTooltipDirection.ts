export type HorizontalTravelDirection = 'left' | 'right';

export interface HorizontalDirectionTracker {
    /** Current inferred horizontal travel direction, or null if not yet established. */
    getDirection(): HorizontalTravelDirection | null;
    /** Reset the travel anchor (e.g. on pointerdown / touchstart / container leave) while preserving direction. */
    resetAnchor(x?: number): void;
    /** Update travel direction from the latest pointer X coordinate using hysteresis to avoid jitter. */
    update(x: number): HorizontalTravelDirection | null;
}

export interface DirectionalTooltipPositionOptions {
    point: [number, number];
    contentSize: [number, number];
    viewSize: [number, number];
    direction: HorizontalTravelDirection | null;
    gap?: number;
    edgePadding?: number;
}

const DEFAULT_FLIP_THRESHOLD_PX = 28;
const INITIAL_DIRECTION_THRESHOLD_PX = 10;

export function createHorizontalDirectionTracker(
    flipThresholdPx = DEFAULT_FLIP_THRESHOLD_PX,
): HorizontalDirectionTracker {
    let direction: HorizontalTravelDirection | null = null;
    let anchorX: number | null = null;

    function resetAnchor(x?: number): void {
        anchorX = typeof x === 'number' && Number.isFinite(x) ? x : null;
    }

    function update(x: number): HorizontalTravelDirection | null {
        if (!Number.isFinite(x)) {
            return direction;
        }

        if (anchorX === null) {
            anchorX = x;

            return direction;
        }

        if (direction === null) {
            if (x >= anchorX + INITIAL_DIRECTION_THRESHOLD_PX) {
                direction = 'right';
                anchorX = x;
            } else if (x <= anchorX - INITIAL_DIRECTION_THRESHOLD_PX) {
                direction = 'left';
                anchorX = x;
            }

            return direction;
        }

        if (direction === 'right') {
            if (x > anchorX) {
                anchorX = x;
            } else if (x <= anchorX - flipThresholdPx) {
                direction = 'left';
                anchorX = x;
            }

            return direction;
        }

        if (x < anchorX) {
            anchorX = x;
        } else if (x >= anchorX + flipThresholdPx) {
            direction = 'right';
            anchorX = x;
        }

        return direction;
    }

    return {
        getDirection: () => direction,
        resetAnchor,
        update,
    };
}

const sharedGroupTrackers = new Map<
    string,
    { tracker: HorizontalDirectionTracker; refs: number }
>();

export function acquireGroupDirectionTracker(
    group: string,
): HorizontalDirectionTracker {
    const existing = sharedGroupTrackers.get(group);

    if (existing) {
        existing.refs += 1;

        return existing.tracker;
    }

    const tracker = createHorizontalDirectionTracker();
    sharedGroupTrackers.set(group, { tracker, refs: 1 });

    return tracker;
}

export function releaseGroupDirectionTracker(group: string): void {
    const existing = sharedGroupTrackers.get(group);

    if (!existing) {
        return;
    }

    existing.refs -= 1;

    if (existing.refs <= 0) {
        sharedGroupTrackers.delete(group);
    }
}

/**
 * Compute [x, y] tooltip coordinates so the popup trails behind the pointer's
 * horizontal travel direction (keeping upcoming chart data ahead of the cursor clear),
 * automatically flipping to the opposite side near chart edges.
 */
export function computeDirectionalTooltipPosition({
    point,
    contentSize,
    viewSize,
    direction,
    gap = 14,
    edgePadding = 8,
}: DirectionalTooltipPositionOptions): [number, number] {
    const [pointX, pointY] = point;
    const [contentWidth, contentHeight] = contentSize;
    const [viewWidth, viewHeight] = viewSize;

    const leftX = pointX - contentWidth - gap;
    const rightX = pointX + gap;

    const fitsLeft = leftX >= edgePadding;
    const fitsRight = rightX + contentWidth <= viewWidth - edgePadding;

    // Trail behind movement: moving right -> popup on left; moving left -> popup on right.
    // Before a direction is established, default to whichever side has more space.
    const preferLeft =
        direction === 'right'
            ? true
            : direction === 'left'
              ? false
              : pointX >= viewWidth / 2;

    let x: number;

    if (preferLeft) {
        if (fitsLeft) {
            x = leftX;
        } else if (fitsRight) {
            x = rightX;
        } else {
            x = pointX >= viewWidth / 2 ? leftX : rightX;
        }
    } else if (fitsRight) {
        x = rightX;
    } else if (fitsLeft) {
        x = leftX;
    } else {
        x = pointX >= viewWidth / 2 ? leftX : rightX;
    }

    const maxX = Math.max(edgePadding, viewWidth - contentWidth - edgePadding);
    const clampedX = Math.min(Math.max(edgePadding, x), maxX);

    const edgeY = Math.min(
        edgePadding,
        Math.max(0, (viewHeight - contentHeight) / 2),
    );
    const maxY = Math.max(edgeY, viewHeight - contentHeight - edgeY);
    const clampedY = Math.min(
        Math.max(edgeY, pointY - contentHeight / 2),
        maxY,
    );

    return [Math.round(clampedX), Math.round(clampedY)];
}
