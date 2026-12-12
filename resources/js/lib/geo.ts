export const EARTH_RADIUS_METERS = 6371000;

export type LatLngInput =
    | readonly [number, number]
    | { readonly lat: number; readonly lng: number };

export interface GeoBounds {
    minLat: number;
    maxLat: number;
    minLng: number;
    maxLng: number;
}

export interface ProjectedSvgPoint {
    x: number;
    y: number;
}

export interface EquirectangularProjectorOptions {
    width: number;
    height: number;
    padding?: number;
    offsetX?: number;
    offsetY?: number;
    minSpan?: number;
}

export interface EquirectangularProjector {
    bounds: GeoBounds;
    project: (lat: number, lng: number) => ProjectedSvgPoint;
}

export interface ProjectCoordinatesToSvgOptions extends EquirectangularProjectorOptions {
    decimals?: number;
    boundsPoints?: ReadonlyArray<LatLngInput>;
}

export interface ProjectedSvgRoute {
    coords: ProjectedSvgPoint[];
    pathD: string;
    start: ProjectedSvgPoint;
    end: ProjectedSvgPoint;
    bounds: GeoBounds;
}

function readLatLng(point: LatLngInput): [number, number] {
    if (Array.isArray(point)) {
        return [point[0], point[1]];
    }

    const obj = point as { readonly lat: number; readonly lng: number };

    return [obj.lat, obj.lng];
}

/**
 * Compute spherical Haversine distance in meters between two latitude/longitude coordinates.
 */
export function haversineMeters(
    lat1: number,
    lng1: number,
    lat2: number,
    lng2: number,
): number {
    const phi1 = (lat1 * Math.PI) / 180;
    const phi2 = (lat2 * Math.PI) / 180;
    const dPhi = ((lat2 - lat1) * Math.PI) / 180;
    const dLambda = ((lng2 - lng1) * Math.PI) / 180;
    const sinHalfPhi = Math.sin(dPhi / 2);
    const sinHalfLambda = Math.sin(dLambda / 2);
    const a =
        sinHalfPhi * sinHalfPhi +
        Math.cos(phi1) * Math.cos(phi2) * sinHalfLambda * sinHalfLambda;
    const clampedA = Math.min(1, Math.max(0, a));

    return (
        2 *
        EARTH_RADIUS_METERS *
        Math.atan2(Math.sqrt(clampedA), Math.sqrt(1 - clampedA))
    );
}

/**
 * Compute the geographic bounding box for a non-empty list of coordinates.
 */
export function computeGeoBounds(
    points: ReadonlyArray<LatLngInput>,
): GeoBounds | null {
    if (points.length === 0) {
        return null;
    }

    let minLat = Number.POSITIVE_INFINITY;
    let maxLat = Number.NEGATIVE_INFINITY;
    let minLng = Number.POSITIVE_INFINITY;
    let maxLng = Number.NEGATIVE_INFINITY;

    for (const point of points) {
        const [lat, lng] = readLatLng(point);

        if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
            continue;
        }

        if (lat < minLat) {
            minLat = lat;
        }

        if (lat > maxLat) {
            maxLat = lat;
        }

        if (lng < minLng) {
            minLng = lng;
        }

        if (lng > maxLng) {
            maxLng = lng;
        }
    }

    if (
        !Number.isFinite(minLat) ||
        !Number.isFinite(maxLat) ||
        !Number.isFinite(minLng) ||
        !Number.isFinite(maxLng)
    ) {
        return null;
    }

    return { minLat, maxLat, minLng, maxLng };
}

/**
 * Create a centered, aspect-preserving equirectangular projector fitted to a viewport rectangle.
 */
export function createEquirectangularProjector(
    boundsSource: ReadonlyArray<LatLngInput>,
    options: EquirectangularProjectorOptions,
): EquirectangularProjector | null {
    const bounds = computeGeoBounds(boundsSource);

    if (!bounds) {
        return null;
    }

    const {
        width,
        height,
        padding = 0,
        offsetX: boxX = 0,
        offsetY: boxY = 0,
        minSpan = 1e-6,
    } = options;

    const midLatRad = (((bounds.minLat + bounds.maxLat) / 2) * Math.PI) / 180;
    const cosLat = Math.max(0.2, Math.cos(midLatRad));
    const actualSpanX = (bounds.maxLng - bounds.minLng) * cosLat;
    const actualSpanY = bounds.maxLat - bounds.minLat;
    const scaleSpanX = Math.max(minSpan, actualSpanX);
    const scaleSpanY = Math.max(minSpan, actualSpanY);

    const innerW = Math.max(1, width - padding * 2);
    const innerH = Math.max(1, height - padding * 2);
    const scale = Math.min(innerW / scaleSpanX, innerH / scaleSpanY);

    const drawnW = actualSpanX * scale;
    const drawnH = actualSpanY * scale;
    const originX = boxX + (width - drawnW) / 2;
    const originY = boxY + (height - drawnH) / 2;

    return {
        bounds,
        project: (lat: number, lng: number): ProjectedSvgPoint => ({
            x: originX + (lng - bounds.minLng) * cosLat * scale,
            y: originY + (bounds.maxLat - lat) * scale,
        }),
    };
}

/**
 * Project a coordinate sequence into SVG space and build its SVG path string.
 */
export function projectCoordinatesToSvg(
    points: ReadonlyArray<LatLngInput>,
    options: ProjectCoordinatesToSvgOptions,
): ProjectedSvgRoute | null {
    const validPoints: Array<[number, number]> = [];

    for (const point of points) {
        const [lat, lng] = readLatLng(point);

        if (Number.isFinite(lat) && Number.isFinite(lng)) {
            validPoints.push([lat, lng]);
        }
    }

    if (validPoints.length < 2) {
        return null;
    }

    const { decimals = 1, boundsPoints, ...projectorOptions } = options;
    const boundsSource =
        boundsPoints && boundsPoints.length > 0 ? boundsPoints : validPoints;
    const projector = createEquirectangularProjector(
        boundsSource,
        projectorOptions,
    );

    if (!projector) {
        return null;
    }

    const coords: ProjectedSvgPoint[] = validPoints.map(([lat, lng]) => {
        const projected = projector.project(lat, lng);

        return {
            x: Number(projected.x.toFixed(decimals)),
            y: Number(projected.y.toFixed(decimals)),
        };
    });

    const pathD = coords
        .map((pt, idx) => `${idx === 0 ? 'M' : 'L'}${pt.x} ${pt.y}`)
        .join(' ');

    return {
        coords,
        pathD,
        start: coords[0],
        end: coords[coords.length - 1],
        bounds: projector.bounds,
    };
}

export function trimPolylineByMeters(
    points: [number, number][],
    trimMeters: number,
): [number, number][] {
    if (points.length < 4) {
        return points;
    }

    const cumulative: number[] = [0];

    for (let i = 1; i < points.length; i++) {
        cumulative.push(
            cumulative[i - 1] +
                haversineMeters(
                    points[i - 1][0],
                    points[i - 1][1],
                    points[i][0],
                    points[i][1],
                ),
        );
    }

    const total = cumulative[cumulative.length - 1];

    if (total <= 0) {
        return points;
    }

    const effectiveTrim = total > trimMeters * 2.2 ? trimMeters : total * 0.2;
    const startDist = effectiveTrim;
    const endDist = total - effectiveTrim;

    if (endDist <= startDist) {
        return points;
    }

    const trimmed: [number, number][] = [];

    for (let i = 0; i < points.length - 1; i++) {
        const d0 = cumulative[i];
        const d1 = cumulative[i + 1];
        const segLen = d1 - d0;

        if (d1 < startDist) {
            continue;
        }

        if (d0 > endDist) {
            break;
        }

        if (d0 < startDist && d1 >= startDist && segLen > 0) {
            const t = (startDist - d0) / segLen;
            trimmed.push([
                points[i][0] + (points[i + 1][0] - points[i][0]) * t,
                points[i][1] + (points[i + 1][1] - points[i][1]) * t,
            ]);
        } else if (d0 >= startDist && d0 <= endDist) {
            trimmed.push(points[i]);
        }

        if (d0 <= endDist && d1 > endDist && segLen > 0) {
            const t = (endDist - d0) / segLen;
            trimmed.push([
                points[i][0] + (points[i + 1][0] - points[i][0]) * t,
                points[i][1] + (points[i + 1][1] - points[i][1]) * t,
            ]);
            break;
        }
    }

    if (cumulative[points.length - 1] <= endDist) {
        trimmed.push(points[points.length - 1]);
    }

    return trimmed.length >= 2 ? trimmed : points;
}
