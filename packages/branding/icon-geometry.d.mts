export interface TestBand {
  top: number;
  height: number;
  width: number;
}
export interface Center {
  x: number;
  y: number;
  width: number;
  height: number;
}
export const ICONS: { name: string; size: number; inner: number; band: TestBand }[];
export function enclosingCircle(points: { x: number; y: number }[]): { x: number; y: number; r: number };
export function visibleCenter(data: Uint8ClampedArray | Uint8Array, width: number, height: number): Center;
export function iconPlacement(center: Center, size: number, inner: number): { left: number; top: number; width: number; height: number };
export function testBandRects(size: number, band: TestBand): { x: number; y: number; width: number; height: number; fill: string }[];
export function testBandSvg(size: number, band: TestBand): string;
