import { defaultProductQuantityUnit, productQuantityUnit } from './product-material-quantity';

let fabricModulePromise = null;

const DEFAULT_VIEWPORT = Object.freeze([1, 0, 0, 1, 64, 64]);
const MIN_ZOOM = 0.2;
const MAX_ZOOM = 4;
const HISTORY_LIMIT = 60;

const loadFabric = async () => {
    if (!fabricModulePromise) {
        fabricModulePromise = import('fabric');
    }

    return fabricModulePromise;
};

const cloneJson = (value) => JSON.parse(JSON.stringify(value));

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

const normalizedString = (value) => String(value ?? '').trim();

class PickListCanvasController {
    constructor(config = {}) {
        this.canvasElement = config.canvasElement;
        this.viewportElement = config.viewportElement;
        this.initialData = normalizedString(config.initialData);
        this.initialImage = normalizedString(config.initialImage);
        this.initialColor = normalizedString(config.initialColor) || '#dc2626';
        this.initialBrushSize = Number.parseInt(String(config.initialBrushSize ?? 4), 10) || 4;
        this.onDirty = typeof config.onDirty === 'function' ? config.onDirty : () => {};
        this.onStateChange = typeof config.onStateChange === 'function' ? config.onStateChange : () => {};

        this.canvas = null;
        this.fabric = null;
        this.tool = 'draw';
        this.brushColor = this.initialColor;
        this.brushSize = clamp(this.initialBrushSize, 1, 48);
        this.isPanning = false;
        this.lastPanPoint = null;
        this.activeTouchPointers = new Map();
        this.isTouchGestureActive = false;
        this.pinchState = null;
        this.history = [];
        this.historyIndex = -1;
        this.suspendHistory = false;
        this.cachedSavePayload = null;
        this.resizeObserver = null;
        this.windowResizeHandler = null;
        this.pointerDownHandler = null;
        this.pointerMoveHandler = null;
        this.pointerUpHandler = null;
        this.draftObject = null;
        this.shapeStart = null;
        this.clipboardObjects = [];
        this.pasteOffset = 0;
        this.keyboardActive = false;
        this.keyboardHandler = null;
        this.documentPointerHandler = null;
    }

    async init() {
        if (!(this.canvasElement instanceof HTMLCanvasElement)) {
            throw new Error('Pick list canvas element is missing.');
        }

        this.fabric = await loadFabric();

        this.canvas = new this.fabric.Canvas(this.canvasElement, {
            selection: false,
            preserveObjectStacking: true,
            stopContextMenu: true,
            renderOnAddRemove: true,
            enableRetinaScaling: true,
            allowTouchScrolling: false,
            isDrawingMode: true,
            backgroundColor: '#ffffff',
        });

        this.canvas.skipTargetFind = true;
        this.decorateCanvasSurface();
        this.bindKeyboardShortcuts();
        this.bindCanvasEvents();
        this.bindTouchGestures();
        this.bindResizeHandling();
        this.resizeToViewport();

        if (this.initialData !== '') {
            await this.loadSerializedData(this.initialData);
        } else if (this.initialImage !== '') {
            await this.loadInitialImage(this.initialImage);
        } else {
            this.resetView({ markDirty: false });
        }

        this.applyBrushSettings();
        this.setTool(this.tool, { markDirty: false });
        this.captureHistorySnapshot({ replace: true });
        this.emitState();

        return this;
    }

    decorateCanvasSurface() {
        const targetElements = [
            this.viewportElement,
            this.canvas.wrapperEl,
            this.canvas.upperCanvasEl,
            this.canvas.lowerCanvasEl,
        ].filter((element) => element instanceof HTMLElement);

        targetElements.forEach((element) => {
            element.style.touchAction = 'none';
            element.style.webkitUserSelect = 'none';
            element.style.userSelect = 'none';
        });

        this.canvas.upperCanvasEl.tabIndex = 0;
    }

    bindKeyboardShortcuts() {
        this.documentPointerHandler = (event) => {
            this.keyboardActive = this.viewportElement?.contains(event.target) === true;
            if (this.keyboardActive) {
                this.canvas.upperCanvasEl.focus({ preventScroll: true });
            }
        };
        this.keyboardHandler = async (event) => {
            if (!this.keyboardActive || (!event.metaKey && !event.ctrlKey) || event.altKey) return;
            if (this.canvas.getActiveObject()?.isEditing) return;

            const key = String(event.key || '').toLowerCase();
            if (!['z', 'x', 'c', 'v', 'y'].includes(key)) return;
            event.preventDefault();

            if (key === 'z') {
                event.shiftKey ? this.redo() : this.undo();
            } else if (key === 'y') {
                this.redo();
            } else if (key === 'c') {
                this.copySelection();
            } else if (key === 'x') {
                this.cutSelection();
            } else if (key === 'v') {
                await this.pasteSelection();
            }
        };
        document.addEventListener('pointerdown', this.documentPointerHandler, true);
        document.addEventListener('keydown', this.keyboardHandler);
    }

    copySelection() {
        const selected = this.canvas.getActiveObjects();
        if (selected.length === 0) return;
        this.clipboardObjects = selected.map((object) => object.toObject([
            'globalCompositeOperation',
            'smIsEraser',
            'selectable',
            'evented',
            'hasControls',
            'hasBorders',
        ]));
        this.pasteOffset = 0;
    }

    cutSelection() {
        const selected = [...this.canvas.getActiveObjects()];
        if (selected.length === 0) return;
        this.copySelection();
        this.canvas.discardActiveObject();
        selected.forEach((object) => this.canvas.remove(object));
        this.markObjectChange();
    }

    async pasteSelection() {
        if (this.clipboardObjects.length === 0) return;
        const objects = await this.fabric.util.enlivenObjects(cloneJson(this.clipboardObjects));
        this.pasteOffset += 16;
        objects.forEach((object) => {
            object.set({
                left: Number(object.left || 0) + this.pasteOffset,
                top: Number(object.top || 0) + this.pasteOffset,
                selectable: true,
                evented: true,
                hasControls: true,
                hasBorders: true,
            });
            object.setCoords();
            this.canvas.add(object);
        });
        this.setTool('select', { markDirty: false });
        if (objects.length === 1) {
            this.canvas.setActiveObject(objects[0]);
        } else {
            this.canvas.setActiveObject(new this.fabric.ActiveSelection(objects, { canvas: this.canvas }));
        }
        this.markObjectChange();
    }

    bindCanvasEvents() {
        this.canvas.on('path:created', ({ path }) => {
            if (!path) {
                return;
            }

            path.set({
                selectable: false,
                evented: false,
                hasControls: false,
                hasBorders: false,
                perPixelTargetFind: false,
            });

            if (this.tool === 'erase') {
                path.set({
                    globalCompositeOperation: 'destination-out',
                    stroke: '#000000',
                    smIsEraser: true,
                });
            } else {
                path.set({
                    globalCompositeOperation: 'source-over',
                    smIsEraser: false,
                });
            }

            this.canvas.requestRenderAll();
            this.invalidateExportCache();
            this.captureHistorySnapshot();
            this.onDirty();
            this.emitState();
        });

        this.canvas.on('mouse:wheel', (event) => {
            const pointerEvent = event.e;
            if (!(pointerEvent instanceof WheelEvent)) {
                return;
            }

            pointerEvent.preventDefault();
            pointerEvent.stopPropagation();

            const delta = pointerEvent.deltaY;
            const currentZoom = this.canvas.getZoom();
            const nextZoom = clamp(currentZoom * Math.pow(0.999, delta), MIN_ZOOM, MAX_ZOOM);
            const point = this.fabricPointFromClient(pointerEvent.clientX, pointerEvent.clientY);

            this.canvas.zoomToPoint(point, nextZoom);
            this.canvas.requestRenderAll();
            this.invalidateExportCache();
            this.onDirty();
            this.emitState();
        });

        this.canvas.on('mouse:down', (event) => {
            if (['line', 'rectangle', 'circle', 'text'].includes(this.tool)) {
                this.beginObjectTool(event);
                return;
            }

            if (this.tool !== 'pan' || this.pinchState) {
                return;
            }

            const pointerEvent = event.e;
            if (!(pointerEvent instanceof MouseEvent || pointerEvent instanceof PointerEvent || pointerEvent instanceof TouchEvent)) {
                return;
            }

            this.isPanning = true;
            this.lastPanPoint = this.clientPointFromEvent(pointerEvent);
            this.canvas.defaultCursor = 'grabbing';

            if (typeof pointerEvent.preventDefault === 'function') {
                pointerEvent.preventDefault();
            }
        });

        this.canvas.on('mouse:move', (event) => {
            if (this.draftObject && this.shapeStart) {
                this.updateDraftObject(event);
                return;
            }

            if (!this.isPanning || this.tool !== 'pan' || this.pinchState) {
                return;
            }

            const pointerEvent = event.e;
            const nextPoint = this.clientPointFromEvent(pointerEvent);
            if (!nextPoint || !this.lastPanPoint) {
                return;
            }

            const viewport = Array.isArray(this.canvas.viewportTransform)
                ? [...this.canvas.viewportTransform]
                : [...DEFAULT_VIEWPORT];

            viewport[4] += nextPoint.x - this.lastPanPoint.x;
            viewport[5] += nextPoint.y - this.lastPanPoint.y;

            this.canvas.setViewportTransform(viewport);
            this.canvas.requestRenderAll();
            this.lastPanPoint = nextPoint;

            if (typeof pointerEvent.preventDefault === 'function') {
                pointerEvent.preventDefault();
            }
        });

        this.canvas.on('mouse:up', () => {
            if (this.draftObject) {
                this.finishDraftObject();
                return;
            }

            if (!this.isPanning) {
                return;
            }

            this.isPanning = false;
            this.lastPanPoint = null;
            this.canvas.defaultCursor = 'grab';
            this.invalidateExportCache();
            this.onDirty();
            this.emitState();
        });

        this.canvas.on('text:changed', () => this.markObjectChange());
        this.canvas.on('object:modified', () => this.markObjectChange());
    }

    beginObjectTool(event) {
        const point = this.canvas.getScenePoint(event.e);

        if (this.tool === 'text') {
            if (event.target instanceof this.fabric.IText) {
                this.canvas.setActiveObject(event.target);
                event.target.enterEditing();
                return;
            }
            const text = new this.fabric.IText('Type here', {
                left: point.x,
                top: point.y,
                fill: this.brushColor,
                fontSize: Math.max(16, this.brushSize * 4),
                fontFamily: 'Arial',
                selectable: true,
                evented: true,
            });
            this.canvas.add(text);
            this.canvas.setActiveObject(text);
            text.enterEditing();
            text.selectAll();
            this.markObjectChange();
            return;
        }

        this.shapeStart = point;
        const common = {
            fill: 'transparent',
            stroke: this.brushColor,
            strokeWidth: this.brushSize,
            selectable: false,
            evented: false,
            smDrawingObject: true,
        };
        if (this.tool === 'line') {
            this.draftObject = new this.fabric.Line([point.x, point.y, point.x, point.y], common);
        } else if (this.tool === 'rectangle') {
            this.draftObject = new this.fabric.Rect({
                ...common,
                left: point.x,
                top: point.y,
                width: 1,
                height: 1,
                originX: 'left',
                originY: 'top',
            });
        } else {
            this.draftObject = new this.fabric.Ellipse({ ...common, left: point.x, top: point.y, rx: 1, ry: 1, originX: 'left', originY: 'top' });
        }
        this.canvas.add(this.draftObject);
    }

    updateDraftObject(event) {
        const point = this.canvas.getScenePoint(event.e);
        const start = this.shapeStart;
        if (this.tool === 'line') {
            this.draftObject.set({ x2: point.x, y2: point.y });
        } else {
            const left = Math.min(start.x, point.x);
            const top = Math.min(start.y, point.y);
            const width = Math.abs(point.x - start.x);
            const height = Math.abs(point.y - start.y);
            this.draftObject.set(this.tool === 'rectangle'
                ? { left, top, width, height }
                : { left, top, rx: width / 2, ry: height / 2 });
        }
        this.draftObject.setCoords();
        this.canvas.requestRenderAll();
    }

    finishDraftObject() {
        this.draftObject = null;
        this.shapeStart = null;
        this.markObjectChange();
    }

    markObjectChange() {
        this.canvas.requestRenderAll();
        this.invalidateExportCache();
        this.captureHistorySnapshot();
        this.onDirty();
        this.emitState();
    }

    bindTouchGestures() {
        const upperCanvas = this.canvas.upperCanvasEl;
        if (!(upperCanvas instanceof HTMLCanvasElement)) {
            return;
        }

        this.pointerDownHandler = (event) => {
            if (!(event instanceof PointerEvent) || event.pointerType !== 'touch') {
                return;
            }

            this.activeTouchPointers.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY,
            });

            if (this.activeTouchPointers.size === 2) {
                this.beginTouchGesture();
            }

            if (this.activeTouchPointers.size > 1) {
                event.preventDefault();
            }
        };

        this.pointerMoveHandler = (event) => {
            if (!(event instanceof PointerEvent) || event.pointerType !== 'touch') {
                return;
            }

            if (!this.activeTouchPointers.has(event.pointerId)) {
                return;
            }

            this.activeTouchPointers.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY,
            });

            if (this.activeTouchPointers.size < 2 || !this.pinchState) {
                return;
            }

            event.preventDefault();

            const distance = this.touchDistance();
            if (distance <= 0) {
                return;
            }

            const zoom = clamp(this.pinchState.zoom * (distance / this.pinchState.distance), MIN_ZOOM, MAX_ZOOM);
            const midpoint = this.touchMidpoint();
            const scale = zoom / this.pinchState.zoom;
            const viewport = [...this.pinchState.viewportTransform];

            viewport[0] = zoom;
            viewport[1] = 0;
            viewport[2] = 0;
            viewport[3] = zoom;
            viewport[4] = midpoint.x - (scale * this.pinchState.midpoint.x) + (scale * this.pinchState.viewportTransform[4]);
            viewport[5] = midpoint.y - (scale * this.pinchState.midpoint.y) + (scale * this.pinchState.viewportTransform[5]);

            this.canvas.setViewportTransform(viewport);
            this.canvas.requestRenderAll();
            this.invalidateExportCache();
            this.emitState();
        };

        this.pointerUpHandler = (event) => {
            if (!(event instanceof PointerEvent) || event.pointerType !== 'touch') {
                return;
            }

            this.activeTouchPointers.delete(event.pointerId);

            if (this.activeTouchPointers.size < 2) {
                this.pinchState = null;
            }

            if (this.activeTouchPointers.size === 0 && this.isTouchGestureActive) {
                this.isTouchGestureActive = false;
                this.applyToolMode();
            }

            if (this.activeTouchPointers.size < 2) {
                this.invalidateExportCache();
                this.onDirty();
                this.emitState();
            }
        };

        upperCanvas.addEventListener('pointerdown', this.pointerDownHandler, { passive: false });
        upperCanvas.addEventListener('pointermove', this.pointerMoveHandler, { passive: false });
        upperCanvas.addEventListener('pointerup', this.pointerUpHandler, { passive: false });
        upperCanvas.addEventListener('pointercancel', this.pointerUpHandler, { passive: false });
        upperCanvas.addEventListener('pointerleave', this.pointerUpHandler, { passive: false });
    }

    bindResizeHandling() {
        this.windowResizeHandler = () => this.resizeToViewport();
        window.addEventListener('resize', this.windowResizeHandler);

        if (typeof ResizeObserver === 'function' && this.viewportElement instanceof HTMLElement) {
            this.resizeObserver = new ResizeObserver(() => {
                this.resizeToViewport();
            });
            this.resizeObserver.observe(this.viewportElement);
        }
    }

    resizeToViewport() {
        if (!(this.viewportElement instanceof HTMLElement) || !this.canvas) {
            return;
        }

        const rect = this.viewportElement.getBoundingClientRect();
        const width = Math.max(320, Math.round(rect.width || this.viewportElement.clientWidth || 0));
        const height = Math.max(360, Math.round(rect.height || this.viewportElement.clientHeight || 0));

        this.canvas.setDimensions({
            width,
            height,
        });
        this.canvas.calcOffset();
        this.canvas.requestRenderAll();
    }

    setTool(tool, options = {}) {
        const nextTool = ['select', 'draw', 'erase', 'line', 'rectangle', 'circle', 'text', 'pan'].includes(tool) ? tool : 'draw';
        this.tool = nextTool;
        this.userObjects().forEach((object) => {
            const editableObject = nextTool === 'select'
                || (nextTool === 'text' && object instanceof this.fabric.IText);
            object.set({
                selectable: editableObject,
                evented: editableObject,
                hasControls: editableObject,
                hasBorders: editableObject,
            });
        });
        if (nextTool !== 'select' && nextTool !== 'text') {
            this.canvas.discardActiveObject();
        }
        this.applyToolMode();

        if (options.markDirty !== false) {
            this.invalidateExportCache();
        }

        this.emitState();
    }

    setColor(color) {
        const nextColor = normalizedString(color) || '#dc2626';
        this.brushColor = nextColor;
        this.applyBrushSettings();
        this.emitState();
    }

    setBrushSize(size) {
        this.brushSize = clamp(Number.parseInt(String(size), 10) || 4, 1, 48);
        this.applyBrushSettings();
        this.emitState();
    }

    zoomIn() {
        this.zoomBy(1.15);
    }

    zoomOut() {
        this.zoomBy(1 / 1.15);
    }

    zoomBy(multiplier) {
        const center = new this.fabric.Point(this.canvas.getWidth() / 2, this.canvas.getHeight() / 2);
        const zoom = clamp(this.canvas.getZoom() * multiplier, MIN_ZOOM, MAX_ZOOM);
        this.canvas.zoomToPoint(center, zoom);
        this.canvas.requestRenderAll();
        this.invalidateExportCache();
        this.onDirty();
        this.emitState();
    }

    resetView(options = {}) {
        this.canvas.setViewportTransform([...DEFAULT_VIEWPORT]);
        this.canvas.requestRenderAll();

        if (options.markDirty !== false) {
            this.invalidateExportCache();
            this.onDirty();
        }

        this.emitState();
    }

    clearCanvas(options = {}) {
        this.removeUserObjects();
        this.canvas.requestRenderAll();
        this.invalidateExportCache();
        this.captureHistorySnapshot();

        if (options.markDirty !== false) {
            this.onDirty();
        }

        this.emitState();
    }

    undo() {
        if (this.historyIndex <= 0) {
            return;
        }

        this.historyIndex -= 1;
        this.restoreHistorySnapshot(this.history[this.historyIndex]);
    }

    redo() {
        if (this.historyIndex >= this.history.length - 1) {
            return;
        }

        this.historyIndex += 1;
        this.restoreHistorySnapshot(this.history[this.historyIndex]);
    }

    async exportForSave() {
        if (this.cachedSavePayload) {
            return cloneJson(this.cachedSavePayload);
        }

        const serialized = this.serializeCanvasState();
        if (serialized === null) {
            this.cachedSavePayload = {
                json: null,
                thumbnailDataUrl: '',
                hasContent: false,
            };

            return cloneJson(this.cachedSavePayload);
        }

        this.cachedSavePayload = {
            json: JSON.stringify(serialized),
            thumbnailDataUrl: this.canvas.toDataURL({
                format: 'png',
                multiplier: 0.35,
            }),
            hasContent: true,
        };

        return cloneJson(this.cachedSavePayload);
    }

    exportImageDataUrl() {
        if (!this.hasContent()) {
            return '';
        }

        return this.canvas.toDataURL({
            format: 'png',
            multiplier: 1,
        });
    }

    hasContent() {
        return this.userObjects().length > 0;
    }

    async loadSerializedData(rawJson) {
        const parsed = this.parseSerializedData(rawJson);
        if (!parsed) {
            this.removeUserObjects();
            this.resetView({ markDirty: false });
            return;
        }

        const fabricJson = parsed.canvas ?? parsed;
        const viewportTransform = Array.isArray(parsed.viewport?.transform)
            ? this.normalizeViewportTransform(parsed.viewport.transform)
            : [...DEFAULT_VIEWPORT];

        this.suspendHistory = true;
        this.removeUserObjects();
        await this.canvas.loadFromJSON(fabricJson);
        this.userObjects().forEach((object) => {
            object.set({
                selectable: false,
                evented: false,
                hasControls: false,
                hasBorders: false,
            });
        });
        this.canvas.setViewportTransform(viewportTransform);
        this.canvas.requestRenderAll();
        this.suspendHistory = false;
    }

    async loadInitialImage(dataUrl) {
        const image = await this.fabric.FabricImage.fromURL(dataUrl);
        const availableWidth = Math.max(1, this.canvas.getWidth() - 128);
        const availableHeight = Math.max(1, this.canvas.getHeight() - 128);
        image.scale(Math.min(availableWidth / image.width, availableHeight / image.height, 1));
        image.set({ left: 64, top: 64, selectable: false, evented: false });
        this.canvas.add(image);
        this.resetView({ markDirty: false });
    }

    serializeCanvasState() {
        if (!this.hasContent()) {
            return null;
        }

        return {
            schema_version: 1,
            viewport: {
                transform: this.normalizeViewportTransform(this.canvas.viewportTransform),
            },
            brush: {
                color: this.brushColor,
                size: this.brushSize,
            },
            canvas: this.canvas.toJSON([
                'globalCompositeOperation',
                'smIsEraser',
                'selectable',
                'evented',
                'hasControls',
                'hasBorders',
            ]),
        };
    }

    parseSerializedData(rawJson) {
        const json = normalizedString(rawJson);
        if (json === '') {
            return null;
        }

        try {
            const parsed = JSON.parse(json);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (error) {
            console.warn('Could not parse saved pick list canvas data.', error);
            return null;
        }
    }

    normalizeViewportTransform(transform) {
        if (!Array.isArray(transform) || transform.length !== 6) {
            return [...DEFAULT_VIEWPORT];
        }

        return transform.map((value, index) => {
            const numeric = Number.parseFloat(String(value));
            if (!Number.isFinite(numeric)) {
                return DEFAULT_VIEWPORT[index];
            }

            if (index === 0 || index === 3) {
                return clamp(numeric, MIN_ZOOM, MAX_ZOOM);
            }

            return numeric;
        });
    }

    applyBrushSettings() {
        if (!this.canvas || !['draw', 'erase'].includes(this.tool)) {
            return;
        }

        const brush = new this.fabric.PencilBrush(this.canvas);
        brush.width = this.brushSize;
        brush.color = this.tool === 'erase' ? '#000000' : this.brushColor;
        this.canvas.freeDrawingBrush = brush;
    }

    applyToolMode() {
        if (!this.canvas) {
            return;
        }

        if (!['draw', 'erase'].includes(this.tool) || this.isTouchGestureActive) {
            this.canvas.isDrawingMode = false;
            this.canvas.selection = this.tool === 'select';
            this.canvas.skipTargetFind = !['select', 'text'].includes(this.tool);
            this.canvas.defaultCursor = this.tool === 'pan' ? 'grab' : (this.tool === 'select' ? 'default' : 'crosshair');
            this.canvas.hoverCursor = this.tool === 'pan' ? 'grab' : (this.tool === 'select' ? 'move' : 'crosshair');
            this.canvas.freeDrawingCursor = this.tool === 'erase' ? 'cell' : 'crosshair';
            return;
        }

        this.canvas.isDrawingMode = true;
        this.canvas.selection = false;
        this.canvas.skipTargetFind = true;
        this.canvas.defaultCursor = 'crosshair';
        this.canvas.hoverCursor = 'crosshair';
        this.canvas.freeDrawingCursor = this.tool === 'erase' ? 'cell' : 'crosshair';
        this.applyBrushSettings();
    }

    beginTouchGesture() {
        this.cancelCurrentStroke();
        this.isTouchGestureActive = true;
        this.isPanning = false;
        this.lastPanPoint = null;
        this.pinchState = {
            distance: this.touchDistance(),
            midpoint: this.touchMidpoint(),
            zoom: this.canvas.getZoom(),
            viewportTransform: Array.isArray(this.canvas.viewportTransform)
                ? [...this.canvas.viewportTransform]
                : [...DEFAULT_VIEWPORT],
        };
        this.applyToolMode();
    }

    cancelCurrentStroke() {
        if (!this.canvas) {
            return;
        }

        this.canvas._isCurrentlyDrawing = false;
        this.canvas.clearContext(this.canvas.contextTop);

        if (typeof this.canvas.freeDrawingBrush?._reset === 'function') {
            this.canvas.freeDrawingBrush._reset();
        }
    }

    removeUserObjects() {
        [...this.canvas.getObjects()].forEach((object) => {
            this.canvas.remove(object);
        });
    }

    userObjects() {
        return this.canvas.getObjects();
    }

    invalidateExportCache() {
        this.cachedSavePayload = null;
    }

    captureHistorySnapshot(options = {}) {
        if (this.suspendHistory) {
            return;
        }

        const snapshot = JSON.stringify(this.serializeCanvasState());
        const currentSnapshot = this.historyIndex >= 0 ? this.history[this.historyIndex] : null;
        if (!options.replace && snapshot === currentSnapshot) {
            return;
        }

        if (options.replace) {
            this.history = [snapshot];
            this.historyIndex = 0;
            return;
        }

        this.history = this.history.slice(0, this.historyIndex + 1);
        this.history.push(snapshot);
        if (this.history.length > HISTORY_LIMIT) {
            this.history.shift();
        }
        this.historyIndex = this.history.length - 1;
    }

    async restoreHistorySnapshot(snapshot) {
        const parsed = snapshot === 'null' ? null : snapshot;
        this.suspendHistory = true;

        if (parsed === null) {
            this.removeUserObjects();
            this.resetView({ markDirty: false });
        } else {
            await this.loadSerializedData(parsed);
        }

        this.suspendHistory = false;
        this.invalidateExportCache();
        this.onDirty();
        this.emitState();
    }

    clientPointFromEvent(event) {
        if (!event) {
            return null;
        }

        if ('clientX' in event && 'clientY' in event) {
            return { x: event.clientX, y: event.clientY };
        }

        const touch = event.touches?.[0] || event.changedTouches?.[0];
        if (!touch) {
            return null;
        }

        return { x: touch.clientX, y: touch.clientY };
    }

    fabricPointFromClient(clientX, clientY) {
        const rect = this.canvas.upperCanvasEl.getBoundingClientRect();

        return new this.fabric.Point(clientX - rect.left, clientY - rect.top);
    }

    touchDistance() {
        const points = Array.from(this.activeTouchPointers.values());
        if (points.length < 2) {
            return 0;
        }

        const [first, second] = points;
        return Math.hypot(second.x - first.x, second.y - first.y);
    }

    touchMidpoint() {
        const points = Array.from(this.activeTouchPointers.values());
        if (points.length < 2) {
            return { x: 0, y: 0 };
        }

        const [first, second] = points;
        return {
            x: (first.x + second.x) / 2,
            y: (first.y + second.y) / 2,
        };
    }

    emitState() {
        this.onStateChange({
            tool: this.tool,
            color: this.brushColor,
            brushSize: this.brushSize,
            canUndo: this.historyIndex > 0,
            canRedo: this.historyIndex >= 0 && this.historyIndex < this.history.length - 1,
            zoomPercent: Math.round(this.canvas.getZoom() * 100),
            hasContent: this.hasContent(),
        });
    }

    dispose() {
        if (this.documentPointerHandler) {
            document.removeEventListener('pointerdown', this.documentPointerHandler, true);
            this.documentPointerHandler = null;
        }
        if (this.keyboardHandler) {
            document.removeEventListener('keydown', this.keyboardHandler);
            this.keyboardHandler = null;
        }
        if (this.resizeObserver) {
            this.resizeObserver.disconnect();
            this.resizeObserver = null;
        }

        if (this.windowResizeHandler) {
            window.removeEventListener('resize', this.windowResizeHandler);
            this.windowResizeHandler = null;
        }

        if (this.canvas?.upperCanvasEl instanceof HTMLCanvasElement) {
            const upperCanvas = this.canvas.upperCanvasEl;
            if (this.pointerDownHandler) {
                upperCanvas.removeEventListener('pointerdown', this.pointerDownHandler);
            }
            if (this.pointerMoveHandler) {
                upperCanvas.removeEventListener('pointermove', this.pointerMoveHandler);
            }
            if (this.pointerUpHandler) {
                upperCanvas.removeEventListener('pointerup', this.pointerUpHandler);
                upperCanvas.removeEventListener('pointercancel', this.pointerUpHandler);
                upperCanvas.removeEventListener('pointerleave', this.pointerUpHandler);
            }
        }

        if (this.canvas) {
            this.canvas.dispose();
            this.canvas = null;
        }
    }
}

const pickListToolbarButtonClasses = (isActive = false) => {
    const base = 'inline-flex h-9 w-9 items-center justify-center rounded-md border text-sm transition disabled:cursor-not-allowed disabled:opacity-40';

    if (isActive) {
        return `${base} border-primary-color bg-primary-color text-white`;
    }

    return `${base} border-gray-300 bg-white text-gray-700 hover:bg-gray-50`;
};

window.SM = window.SM || {};
window.SM.drawingCanvas = (config = {}) => ({
    canvasController: null,
    canvasLoading: false,
    canvasReady: false,
    canvasError: '',
    canvasTool: 'draw',
    canvasColor: '#111827',
    canvasBrushSize: 3,
    canvasCanUndo: false,
    canvasCanRedo: false,
    canvasZoomPercent: 100,
    async initCanvas() {
        if (this.canvasController || this.canvasLoading) return;
        this.canvasLoading = true;
        try {
            this.canvasController = await new PickListCanvasController({
                canvasElement: this.$refs.pickListCanvas,
                viewportElement: this.$refs.pickListCanvasViewport,
                initialData: config.initialData,
                initialImage: config.initialImage,
                initialColor: this.canvasColor,
                initialBrushSize: this.canvasBrushSize,
                onDirty: () => {},
                onStateChange: (state) => this.syncCanvasUiState(state),
            }).init();
            this.canvasReady = true;
        } catch (error) {
            console.error(error);
            this.canvasError = 'Could not load the drawing editor.';
        } finally {
            this.canvasLoading = false;
        }
    },
    syncCanvasUiState(state = {}) {
        this.canvasTool = String(state.tool || this.canvasTool);
        this.canvasColor = normalizedString(state.color) || this.canvasColor;
        this.canvasBrushSize = Number(state.brushSize || this.canvasBrushSize);
        this.canvasCanUndo = Boolean(state.canUndo);
        this.canvasCanRedo = Boolean(state.canRedo);
        this.canvasZoomPercent = Number(state.zoomPercent || 100);
    },
    canvasToolButtonClass(tool) { return pickListToolbarButtonClasses(this.canvasTool === tool); },
    canvasActionButtonClass() { return pickListToolbarButtonClasses(false); },
    setCanvasTool(tool) { this.canvasController?.setTool(tool); },
    setCanvasColor(color) { this.canvasColor = color; this.canvasController?.setColor(color); },
    setCanvasBrushSize(size) { this.canvasBrushSize = Number(size); this.canvasController?.setBrushSize(size); },
    zoomCanvasIn() { this.canvasController?.zoomIn(); },
    zoomCanvasOut() { this.canvasController?.zoomOut(); },
    resetCanvasView() { this.canvasController?.resetView(); },
    clearCanvasDrawing() { this.canvasController?.clearCanvas(); },
    undoCanvas() { this.canvasController?.undo(); },
    redoCanvas() { this.canvasController?.redo(); },
    exportCanvasPng() {
        const dataUrl = this.canvasController?.exportImageDataUrl() || '';
        if (!dataUrl) return;
        const link = document.createElement('a');
        link.href = dataUrl;
        link.download = `${String(config.exportName || 'drawing').replace(/[^a-z0-9]+/gi, '-').replace(/^-+|-+$/g, '').toLowerCase() || 'drawing'}.png`;
        link.click();
    },
    async saveDrawing() {
        if (!this.canvasController) return;
        const exported = await this.canvasController.exportForSave();
        if (this.$refs.canvasDataInput) this.$refs.canvasDataInput.value = exported.json || '';
        if (this.$refs.canvasImageInput) this.$refs.canvasImageInput.value = this.canvasController.exportImageDataUrl();
    },
});

const registerWorkshopPickListPage = () => {
    window.SM = window.SM || {};

    window.SM.workshopPickListPage = (config = {}) => ({
        saveUrl: config.saveUrl || '',
        csrfToken: config.csrfToken || '',
        templateItems: Array.isArray(config.templateItems) ? config.templateItems : [],
        customItems: Array.isArray(config.customItems) ? config.customItems : [],
        shelfPickRows: Array.isArray(config.shelfPickRows) ? config.shelfPickRows : [],
        kitSummaries: Array.isArray(config.kitSummaries) ? config.kitSummaries : [],
        materialBudget: config.materialBudget || {},
        productCatalog: Array.isArray(config.productCatalog) ? config.productCatalog : [],
        isCustomized: Boolean(config.isCustomized),
        itemsEditMode: false,
        customItemsDirty: false,
        blueprintMergeMessage: '',
        resetCustomization: false,
        editSnapshot: null,
        nextCustomItemId: 1,
        checkedIds: Array.isArray(config.checkedItemIds) ? config.checkedItemIds : [],
        completedTaskIds: Array.isArray(config.completedTaskIds) ? config.completedTaskIds.map((id) => String(id)) : [],
        taskListIsCustomized: Boolean(config.taskListIsCustomized),
        blueprintTaskAction: '',
        participantsInput: String(config.participantsInput ?? ''),
        maxParticipants: Math.max(1, Number.parseInt(String(config.maxParticipants ?? 5000), 10) || 5000),
        lastParticipantInput: String(config.participantsInput ?? ''),
        participantRevision: 0,
        renderedParticipantRevision: 0,
        pickListViewportWidth: 0,
        notes: String(config.notes ?? ''),
        pickListCanvasDataJson: normalizedString(config.pickListCanvasDataJson),
        pickListCanvasThumbnailData: '',
        pickListCanvasThumbnailUrl: normalizedString(config.pickListCanvasThumbnailUrl),
        submitting: false,
        saving: false,
        saveError: '',
        autosaveTimer: null,
        relativeTimer: null,
        lastSavedAtIso: config.lastSavedAtIso || null,
        lastSavedAbsolute: config.lastSavedAbsolute || null,
        lastSavedRelative: '',
        canvasController: null,
        canvasLoading: false,
        canvasReady: false,
        canvasError: '',
        canvasTool: 'draw',
        canvasColor: '#dc2626',
        canvasBrushSize: 4,
        canvasCanUndo: false,
        canvasCanRedo: false,
        canvasZoomPercent: 100,
        init() {
            this.pickListViewportWidth = window.innerWidth;
            this.customItems = this.cloneItems(this.customItems);
            this.templateItems = this.cloneItems(this.templateItems);
            const validShelfRowKeys = this.currentItemIds();
            this.checkedIds = this.checkedIds
                .map((id) => String(id))
                .filter((id) => validShelfRowKeys.includes(id));
            this.nextCustomItemId = this.computeNextCustomItemId(this.currentItems());

            this.relativeTimer = window.SM.startRelativeTimeTicker(() => {
                this.refreshSavedRelative();
            });

            this.$nextTick(() => {
                this.resizeNotesField();
            });
        },
        destroy() {
            this.relativeTimer = window.SM.clearInterval(this.relativeTimer);
            this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);

            if (this.canvasController) {
                this.canvasController.dispose();
                this.canvasController = null;
            }
        },
        cloneItems(items) {
            return Array.isArray(items)
                ? items.map((item) => this.normalizeItem(item)).filter((item) => item !== null)
                : [];
        },
        previousItemForNewRow(items) {
            if (!Array.isArray(items) || items.length === 0) {
                return null;
            }

            for (let index = items.length - 1; index >= 0; index -= 1) {
                const item = items[index];
                if (!this.isBlankCustomItem(item)) {
                    return item;
                }
            }

            return null;
        },
        isBlankCustomItem(item) {
            return String(item?.item_name ?? '').trim() === '' && !item?.product_id;
        },
        productItemLabel(item) {
            const productId = Number.parseInt(String(item?.product_id ?? 0), 10) || 0;
            const product = this.productCatalog.find((option) => Number(option.id) === productId);

            return product?.name || '';
        },
        selectCustomProductItem(index) {
            const item = this.customItems[index];
            if (!item) {
                return;
            }

            item.cut_size_id = null;
            item.product_variant_id = null;
            item.length = null;
            item.length_unit = this.productCatalog.find(option => Number(option.id) === Number(item.product_id))?.measure_unit || 'mm';
            item.quantity_unit = item.product_id ? defaultProductQuantityUnit(this.productCatalog.find(option => Number(option.id) === Number(item.product_id))) : null;
            item.item_name = item.product_id ? this.productItemLabel(item) : item.item_name;
            this.handleCustomItemChange(index);
        },
        normalizeItem(item) {
            if (!item || typeof item !== 'object') {
                return null;
            }

            const id = Number.parseInt(String(item.id ?? 0), 10) || 0;
            const productId = Number.parseInt(String(item.product_id ?? 0), 10) || null;
            const itemName = this.productItemLabel({ product_id: productId }) || String(item.item_name ?? '').trim();
            const quantityType = String(item.quantity_type ?? 'per_participant');
            const quantityValue = Math.max(1, Number.parseInt(String(item.quantity_value ?? 1), 10) || 1);
            const sortOrder = Math.max(0, Number.parseInt(String(item.sort_order ?? 0), 10) || 0);
            return {
                id,
                item_name: itemName,
                product_id: productId,
                product_variant_id: productId ? Number(item.product_variant_id) || null : null,
                quantity_unit: productId ? productQuantityUnit(this.productCatalog.find(option => Number(option.id) === productId), item) : null,
                cut_size_id: Number(item.cut_size_id) || null,
                length: item.length === '' || item.length === undefined || item.length === null ? null : Number(item.length),
                length_unit: item.length ? item.length_unit : null,
                quantity_type: ['fixed', 'per_participant'].includes(quantityType) ? quantityType : 'per_participant',
                quantity_value: quantityValue,
                sort_order: sortOrder,
            };
        },
        computeNextCustomItemId(items) {
            const maxId = Array.isArray(items)
                ? items.reduce((result, item) => {
                    const itemId = Number.parseInt(String(item?.id ?? 0), 10) || 0;
                    return itemId > result ? itemId : result;
                }, 0)
                : 0;

            return maxId + 1;
        },
        currentItems() {
            if (this.itemsEditMode) {
                return this.customItems;
            }

            return this.isCustomized ? this.customItems : this.templateItems;
        },
        itemMergeKey(item) {
            const itemName = String(item?.item_name ?? '').trim().toLocaleLowerCase().replace(/\s+/g, ' ');
            const productId = Number.parseInt(String(item?.product_id ?? 0), 10) || 0;
            const quantityUnit = productQuantityUnit(this.productCatalog.find(option => Number(option.id) === productId), item);
            return productId > 0 ? `product:${productId}:variant:${item.product_variant_id || ''}:quantity:${quantityUnit}:cut:${item.cut_size_id || ''}:length:${item.length || ''}:${item.length ? item.length_unit || '' : ''}` : `name:${itemName}`;
        },
        async addMissingBlueprintItems() {
            if (this.itemsEditMode || this.templateItems.length === 0) {
                return;
            }

            const existingItems = this.isCustomized ? this.customItems : this.templateItems;
            const existingKeys = new Set(existingItems
                .filter((item) => !this.isBlankCustomItem(item))
                .map((item) => this.itemMergeKey(item)));
            const missing = this.templateItems.filter((item) => {
                const key = this.itemMergeKey(item);
                if (existingKeys.has(key)) {
                    return false;
                }
                existingKeys.add(key);
                return true;
            });

            if (missing.length === 0) {
                this.blueprintMergeMessage = '';
                window.SM?.notice?.('Pick list up to date', 'There are no missing items to add.', 'info', {
                    toast: true,
                    timer: 3000,
                });
                return;
            }

            this.blueprintMergeMessage = '';
            await this.startItemEditing();
            if (!this.itemsEditMode) {
                this.blueprintMergeMessage = 'The item editor could not be opened. Try again after saving the current changes.';
                return;
            }
            this.customItems = this.customItems.filter((item) => !this.isBlankCustomItem(item));
            this.customItems.push(...missing.map((item, index) => ({
                ...this.normalizeItem(item),
                id: this.nextCustomItemId++,
                sort_order: (this.customItems.length + index + 1) * 10,
            })));
            this.ensureTrailingBlankCustomItem();
            this.isCustomized = true;
            this.customItemsDirty = true;

            await this.stopItemEditing();
            if (this.itemsEditMode || this.saveError !== '') {
                this.blueprintMergeMessage = 'The missing items could not be saved. Review the editor and try again.';
                return;
            }

            this.blueprintMergeMessage = `Added ${missing.length} missing item${missing.length === 1 ? '' : 's'} from the blueprint.`;
        },
        currentItemIds() {
            return [
                ...this.kitSummaries.map((kit) => String(kit?.key ?? '')).filter((key) => key !== ''),
                ...this.shelfPickRows.map((row) => String(row?.key ?? '')).filter((key) => key !== ''),
            ];
        },
        pickListEntryGroups() {
            const byName = (left, right) => String(left?.item_name ?? '').localeCompare(
                String(right?.item_name ?? ''),
                undefined,
                { sensitivity: 'base', numeric: true },
            );
            const groups = [];

            [...this.kitSummaries].sort(byName).forEach((kit) => {
                const entries = [{ key: String(kit.key), kind: 'kit', item: kit }];
                (Array.isArray(kit.contents) ? kit.contents : []).forEach((item, index) => {
                    entries.push({
                        key: String(kit.key) + ':part:' + String(item.key ?? index),
                        kind: 'component',
                        item,
                    });
                });
                groups.push(entries);
            });

            [...this.shelfPickRows].sort(byName).forEach((row) => {
                groups.push([{ key: String(row.key), kind: 'item', item: row }]);
            });

            return groups;
        },
        pickListEntryColumns() {
            const groups = this.pickListEntryGroups();
            const entryCount = groups.reduce((total, group) => total + group.length, 0);
            if (entryCount === 0) {
                return [];
            }

            const viewportWidth = Number(this.pickListViewportWidth) || window.innerWidth;
            const requestedColumnCount = viewportWidth >= 1024 ? 3 : (viewportWidth >= 640 ? 2 : 1);
            const columnCount = Math.min(requestedColumnCount, entryCount);
            const entriesPerColumn = Math.ceil(entryCount / columnCount);
            const columns = [[]];
            let columnIndex = 0;
            let currentColumnEntryCount = 0;

            groups.forEach((group) => {
                const maxKitEntriesPerColumn = Math.max(entriesPerColumn, 3);
                const chunkSize = group[0]?.kind === 'kit' && group.length > maxKitEntriesPerColumn
                    ? entriesPerColumn
                    : group.length;

                for (let offset = 0; offset < group.length; offset += chunkSize) {
                    const chunk = group.slice(offset, offset + chunkSize);
                    if (
                        currentColumnEntryCount > 0
                        && currentColumnEntryCount + chunk.length > entriesPerColumn
                        && columnIndex < columnCount - 1
                    ) {
                        columnIndex += 1;
                        columns[columnIndex] = [];
                        currentColumnEntryCount = 0;
                    }

                    columns[columnIndex].push(...chunk);
                    currentColumnEntryCount += chunk.length;
                }
            });

            return columns;
        },
        allItemsChecked() {
            const itemIds = this.currentItemIds();

            return itemIds.length > 0 && itemIds.every((id) => this.checkedIds.includes(id));
        },
        someItemsChecked() {
            const itemIds = this.currentItemIds();

            return itemIds.some((id) => this.checkedIds.includes(id));
        },
        allItemsCheckState() {
            if (this.allItemsChecked()) {
                return 'checked';
            }

            if (this.someItemsChecked()) {
                return 'mixed';
            }

            return 'unchecked';
        },
        setAllItemsChecked(checked) {
            this.checkedIds = checked ? this.currentItemIds() : [];
            this.scheduleAutosave();
        },
        shelfRowLabel(row) {
            const quantity = Number(row?.quantity ?? 0);
            const name = String(row?.item_name ?? '').trim();
            const unit = String(row?.unit ?? '').trim();
            const count = Math.abs(quantity - 1) < 0.0005 ? 1 : 2;
            const itemLabel = window.SM.pluralize(name, count);
            if (String(row?.kind) === 'manual' || unit === '') {
                return `${this.formatQuantity(quantity)} x ${itemLabel}`;
            }

            if (['each', 'unit', 'units'].includes(unit.toLowerCase())) {
                return `${this.formatQuantity(quantity)} x ${itemLabel}`;
            }

            return `${this.formatQuantity(quantity)} ${window.SM.pluralize(unit, count)} of ${itemLabel}`;
        },
        kitChecklistLabel(kit) {
            const quantity = Number(kit?.required ?? 0);
            const count = Math.abs(quantity - 1) < 0.0005 ? 1 : 2;
            return this.formatQuantity(quantity) + ' ' + window.SM.pluralize(String(kit?.item_name ?? '').trim(), count);
        },
        kitComponentLabel(item) {
            const quantity = Number(item?.quantity ?? 0);
            const count = Math.abs(quantity - 1) < 0.0005 ? 1 : 2;
            const name = window.SM.pluralize(String(item?.item_name ?? '').trim(), count);
            const unit = item?.is_kit ? '' : String(item?.unit ?? '').trim();

            if (unit === '' || ['each', 'unit', 'units'].includes(unit.toLowerCase())) {
                return this.formatQuantity(quantity) + ' × ' + name;
            }

            return this.formatQuantity(quantity) + ' ' + window.SM.pluralize(unit, count) + ' of ' + name;
        },
        kitComponentNote(item) {
            return [item?.note ? 'Per kit: ' + item.note : '', item?.raw_note || ''].filter(Boolean).join(' · ');
        },
        kitAssemblyStatus(kit) {
            return kit?.no_recipe ? 'Add a recipe to see preparation items' : 'Recipe quantities for this workshop';
        },
        customItemsEnabled() {
            return this.isCustomized || this.customItemsDirty;
        },
        resetToTemplate() {
            if (!this.isCustomized || this.saving) {
                return;
            }

            this.resetCustomization = true;
            this.isCustomized = false;
            this.itemsEditMode = false;
            this.customItems = [];
            this.customItemsDirty = false;
            this.editSnapshot = null;
            this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);
            this.scheduleAutosave();
        },
        hasTrailingBlankCustomItem() {
            if (this.customItems.length === 0) {
                return false;
            }

            const lastItem = this.customItems[this.customItems.length - 1];
            return this.isBlankCustomItem(lastItem);
        },
        ensureTrailingBlankCustomItem() {
            const nonBlankItems = this.customItems.filter((item) => !this.isBlankCustomItem(item));
            const previousItem = nonBlankItems.length > 0 ? nonBlankItems[nonBlankItems.length - 1] : null;
            this.customItems = [...nonBlankItems, this.newCustomItem(previousItem)];
            this.nextCustomItemId = this.computeNextCustomItemId(this.customItems);
        },
        handleCustomItemChange(index) {
            this.customItemsDirty = true;
            const lastIndex = this.customItems.length - 1;

            if (index !== lastIndex || this.isBlankCustomItem(this.customItems[lastIndex])) {
                this.scheduleAutosave();
                return;
            }

            if (!this.hasTrailingBlankCustomItem()) {
                this.customItems.push(this.newCustomItem(this.customItems[lastIndex]));
            }

            this.scheduleAutosave();
        },
        normalizeCustomItemQuantity(index) {
            const item = this.customItems[index];
            if (!item) {
                return;
            }

            item.quantity_value = Math.max(1, Number.parseInt(String(item.quantity_value ?? 1), 10) || 1);
            this.customItemsDirty = true;
        },
        newCustomItem(previousItem = null) {
            const id = this.nextCustomItemId++;
            const previousType = String(previousItem?.quantity_type ?? '');

            return {
                id,
                item_name: '',
                product_id: null,
                product_variant_id: null,
                cut_size_id: null, length: null, length_unit: 'mm', quantity_unit: null,
                quantity_type: ['fixed', 'per_participant'].includes(previousType) ? previousType : 'per_participant',
                quantity_value: 1,
                sort_order: this.customItems.length * 10,
            };
        },
        async startItemEditing() {
            if (!this.itemsEditMode) {
                if (this.saving) {
                    return;
                }

                this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);
                await this.autosave({ showFailure: true });
                if (this.saveError !== '' || this.saving) {
                    return;
                }

                this.editSnapshot = {
                    isCustomized: this.isCustomized,
                    customItems: this.cloneItems(this.customItems),
                    checkedIds: [...this.checkedIds],
                    nextCustomItemId: this.nextCustomItemId,
                };
                this.customItems = this.cloneItems(this.isCustomized ? this.customItems : this.templateItems);
                this.ensureTrailingBlankCustomItem();
                if (this.customItems.length === 0) {
                    this.customItems = [this.newCustomItem()];
                }
                this.itemsEditMode = true;
                this.customItemsDirty = false;
            }
        },
        async stopItemEditing() {
            if (!this.itemsEditMode) {
                return;
            }

            const hasPendingChanges = this.customItemsDirty || this.resetCustomization;
            this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);
            if (hasPendingChanges) {
                await this.autosave({
                    showFailure: true,
                    includeItemDraftItems: true,
                });

                if (this.saveError !== '') {
                    return;
                }
            }

            if (this.isCustomized) {
                this.customItems = this.normalizeCustomItems();
                this.nextCustomItemId = this.computeNextCustomItemId(this.customItems);
            } else {
                this.customItems = [];
            }

            this.itemsEditMode = false;
            this.customItemsDirty = false;
            this.editSnapshot = null;
        },
        cancelItemEditing() {
            if (!this.itemsEditMode) {
                return;
            }

            this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);

            if (this.editSnapshot) {
                this.isCustomized = this.editSnapshot.isCustomized;
                this.customItems = this.cloneItems(this.editSnapshot.customItems);
                this.checkedIds = [...this.editSnapshot.checkedIds];
                this.nextCustomItemId = this.editSnapshot.nextCustomItemId;
            } else if (this.isCustomized) {
                this.customItems = this.cloneItems(this.customItems);
                this.nextCustomItemId = this.computeNextCustomItemId(this.customItems);
            } else {
                this.customItems = [];
                this.nextCustomItemId = this.computeNextCustomItemId(this.templateItems);
            }

            if (!this.isCustomized) {
                this.customItems = [];
            }

            this.customItemsDirty = false;
            this.resetCustomization = false;
            this.itemsEditMode = false;
            this.saveError = '';
        },
        addCustomItem() {
            if (!this.itemsEditMode) {
                this.startItemEditing();
            }

            this.customItems.push(this.newCustomItem(this.previousItemForNewRow(this.customItems)));
            this.customItemsDirty = true;
            this.scheduleAutosave();
        },
        removeCustomItem(index) {
            this.customItems.splice(index, 1);
            this.checkedIds = this.checkedIds.filter((id) => this.customItems.some((item) => 'item:' + item.id === String(id)));
            this.customItemsDirty = true;
            this.ensureTrailingBlankCustomItem();
            this.scheduleAutosave();
        },
        moveCustomItemUp(index) {
            if (index <= 0) {
                return;
            }

            const previous = this.customItems[index - 1];
            this.customItems[index - 1] = this.customItems[index];
            this.customItems[index] = previous;
            this.customItemsDirty = true;
            this.scheduleAutosave();
        },
        moveCustomItemDown(index) {
            if (index >= this.customItems.length - 1) {
                return;
            }

            const next = this.customItems[index + 1];
            this.customItems[index + 1] = this.customItems[index];
            this.customItems[index] = next;
            this.customItemsDirty = true;
            this.scheduleAutosave();
        },
        normalizeCustomItems() {
            return this.customItems
                .map((item, index) => {
                    const normalized = this.normalizeItem(item);
                    if (!normalized || normalized.item_name === '') {
                        return null;
                    }

                    return {
                        ...normalized,
                        sort_order: (index + 1) * 10,
                    };
                })
                .filter((item) => item !== null)
                .map((item) => ({
                    id: item.id,
                    item_name: item.item_name,
                    product_id: item.product_id,
                    product_variant_id: item.product_variant_id,
                    cut_size_id: item.cut_size_id, length: item.length, length_unit: item.length_unit, quantity_unit: item.quantity_unit,
                    quantity_type: item.quantity_type,
                    quantity_value: item.quantity_value,
                    sort_order: item.sort_order,
                }));
        },
        participantInputChanged(value) {
            this.participantsInput = String(value ?? '');
            if (this.participantsInput === this.lastParticipantInput) {
                return;
            }

            this.lastParticipantInput = this.participantsInput;
            this.participantRevision += 1;
            this.saveError = '';
            this.scheduleAutosave(350);
        },
        pickListUpdating() {
            return this.participantRevision !== this.renderedParticipantRevision;
        },
        normalizeParticipants() {
            return window.SM.toBoundedInt(this.participantsInput, {
                min: 1,
                max: this.maxParticipants,
                allowNull: true,
            });
        },
        formatQuantity(quantity) {
            return Number.parseFloat(Number(quantity || 0).toFixed(3)).toString();
        },
        resizeNotesField() {
            const textarea = this.$refs.pickListNotes;
            if (!(textarea instanceof HTMLTextAreaElement)) {
                return;
            }

            textarea.style.height = 'auto';

            const computedStyle = window.getComputedStyle(textarea);
            const minHeight = Number.parseFloat(computedStyle.minHeight || '0') || 0;
            textarea.style.height = `${Math.max(textarea.scrollHeight, Math.ceil(minHeight))}px`;
        },
        async initCanvas() {
            if (this.canvasController || this.canvasLoading) {
                return;
            }

            const canvasElement = this.$refs.pickListCanvas;
            const viewportElement = this.$refs.pickListCanvasViewport;

            if (!(canvasElement instanceof HTMLCanvasElement) || !(viewportElement instanceof HTMLElement)) {
                this.canvasError = 'Canvas is unavailable on this page.';
                return;
            }

            this.canvasLoading = true;
            this.canvasError = '';

            try {
                const controller = new PickListCanvasController({
                    canvasElement,
                    viewportElement,
                    initialData: this.pickListCanvasDataJson,
                    initialColor: this.canvasColor,
                    initialBrushSize: this.canvasBrushSize,
                    onDirty: () => {
                        this.scheduleAutosave();
                    },
                    onStateChange: (state) => {
                        this.syncCanvasUiState(state);
                    },
                });

                this.canvasController = await controller.init();
                this.canvasReady = true;
            } catch (error) {
                console.error(error);
                this.canvasController = null;
                this.canvasReady = false;
                this.canvasError = 'Could not load the sketch pad.';
            } finally {
                this.canvasLoading = false;
            }
        },
        syncCanvasUiState(state = {}) {
            this.canvasTool = ['select', 'draw', 'erase', 'line', 'rectangle', 'circle', 'text', 'pan'].includes(String(state.tool ?? ''))
                ? String(state.tool)
                : this.canvasTool;
            this.canvasColor = normalizedString(state.color) || this.canvasColor;
            this.canvasBrushSize = clamp(Number.parseInt(String(state.brushSize), 10) || this.canvasBrushSize, 1, 48);
            this.canvasCanUndo = Boolean(state.canUndo);
            this.canvasCanRedo = Boolean(state.canRedo);
            this.canvasZoomPercent = Math.max(0, Number.parseInt(String(state.zoomPercent ?? this.canvasZoomPercent), 10) || this.canvasZoomPercent);
        },
        canvasToolButtonClass(tool) {
            return pickListToolbarButtonClasses(this.canvasTool === tool);
        },
        canvasActionButtonClass() {
            return pickListToolbarButtonClasses(false);
        },
        setCanvasTool(tool) {
            if (!this.canvasController) {
                return;
            }

            this.canvasController.setTool(tool);
        },
        setCanvasColor(color) {
            this.canvasColor = color;
            if (!this.canvasController) {
                return;
            }

            this.canvasController.setColor(color);
        },
        setCanvasBrushSize(size) {
            this.canvasBrushSize = clamp(Number.parseInt(String(size), 10) || 4, 1, 48);
            if (!this.canvasController) {
                return;
            }

            this.canvasController.setBrushSize(this.canvasBrushSize);
        },
        zoomCanvasIn() {
            this.canvasController?.zoomIn();
        },
        zoomCanvasOut() {
            this.canvasController?.zoomOut();
        },
        resetCanvasView() {
            this.canvasController?.resetView();
        },
        clearCanvasDrawing() {
            this.canvasController?.clearCanvas();
        },
        undoCanvas() {
            this.canvasController?.undo();
        },
        redoCanvas() {
            this.canvasController?.redo();
        },
        scheduleAutosave(delay = 900) {
            if (this.submitting || this.itemsEditMode) {
                return;
            }

            this.autosaveTimer = window.SM.scheduleDebounce(this.autosaveTimer, () => {
                this.autosave();
            }, delay);
        },
        async syncCanvasStateForSave() {
            if (!this.canvasController) {
                return;
            }

            const exported = await this.canvasController.exportForSave();
            this.pickListCanvasDataJson = exported.json || '';
            this.pickListCanvasThumbnailData = exported.thumbnailDataUrl || '';
            this.pickListCanvasThumbnailUrl = exported.hasContent ? normalizedString(exported.thumbnailDataUrl) : '';
        },
        buildSavePayload(options = {}) {
            const normalizedCustomItems = this.normalizeCustomItems();
            const shouldPersistCustomItems = (this.isCustomized || this.customItemsDirty)
                && !this.resetCustomization
                && (options.includeItemDraftItems === true || !this.itemsEditMode);
            const payload = {
                pick_list_participants: this.normalizeParticipants(),
                pick_list_notes: this.notes,
                checked_item_ids: this.checkedIds,
                completed_task_ids: this.completedTaskIds,
                workshop_run_sheet: document.querySelector('input[name="workshop_run_sheet"]')?.value ?? '',
                reset_pick_list_customization: this.resetCustomization ? 1 : 0,
                pick_list_canvas_data: this.pickListCanvasDataJson || null,
                pick_list_canvas_thumbnail_data: this.pickListCanvasThumbnailData || '',
            };

            if (shouldPersistCustomItems) {
                payload.pick_list_custom_items = normalizedCustomItems;
            }

            return payload;
        },
        async autosave(options = {}) {
            if (this.submitting || this.saving) {
                return;
            }

            this.saving = true;
            this.saveError = '';
            let requestParticipantRevision = this.participantRevision;

            try {
                await this.syncCanvasStateForSave();

                requestParticipantRevision = this.participantRevision;
                const data = await window.SM.autosaveJson(this.saveUrl, this.csrfToken, this.buildSavePayload({
                    includeItemDraftItems: options.includeItemDraftItems === true,
                }));
                this.lastSavedAtIso = data.saved_at_iso ?? null;
                this.lastSavedAbsolute = data.saved_at_display ?? null;
                // Leave the old list in place until the latest participant count is saved.
                // A response for a superseded count must not briefly replace it.
                if (requestParticipantRevision === this.participantRevision) {
                    if (Array.isArray(data.checked_item_ids)) {
                        this.checkedIds = data.checked_item_ids.map((id) => String(id));
                    }
                    if (Array.isArray(data.shelf_pick_rows)) {
                        this.shelfPickRows = data.shelf_pick_rows;
                    }
                    if (Array.isArray(data.kit_summaries)) {
                        this.kitSummaries = data.kit_summaries;
                    }
                    if (data.material_budget) this.materialBudget = data.material_budget;
                    this.renderedParticipantRevision = requestParticipantRevision;
                }
                if (Array.isArray(data.completed_task_ids)) {
                    this.completedTaskIds = data.completed_task_ids.map((id) => String(id));
                }
                if (typeof data.pick_list_is_customized === 'boolean') {
                    this.isCustomized = data.pick_list_is_customized;
                }
                const shouldSyncCustomItems = !this.itemsEditMode || this.customItemsDirty || this.isCustomized;
                if (shouldSyncCustomItems && Array.isArray(data.pick_list_custom_items)) {
                    this.customItems = this.cloneItems(data.pick_list_custom_items);
                    if (this.itemsEditMode) {
                        this.ensureTrailingBlankCustomItem();
                    }
                    this.nextCustomItemId = this.computeNextCustomItemId(this.customItems);
                }
                this.customItemsDirty = false;
                this.resetCustomization = false;
                this.pickListCanvasThumbnailUrl = normalizedString(data.pick_list_canvas_thumbnail_url);
                this.refreshSavedRelative();

                if (options.showSuccess === true && window.SM?.notice) {
                    window.SM.notice('Saved', 'Pick list updates have been saved.', 'success', {
                        toast: true,
                        timer: 2500,
                    });
                }
            } catch (error) {
                this.saveError = 'Autosave failed. Use Save to retry.';

                if (options.showFailure === true && window.SM?.notice) {
                    window.SM.notice('Save failed', this.saveError, 'danger', {
                        toast: true,
                        timer: 3500,
                    });
                }
            } finally {
                this.saving = false;
                if (requestParticipantRevision !== this.participantRevision) {
                    // The debounce may have expired during this save. Queue the newest count.
                    this.saveError = '';
                    this.scheduleAutosave(350);
                }
            }
        },
        exportCanvasPng() {
            if (!this.canvasController) {
                this.saveError = 'Canvas is still loading.';
                return;
            }

            const dataUrl = this.canvasController.exportImageDataUrl();
            if (dataUrl === '') {
                if (window.SM?.notice) {
                    window.SM.notice('Nothing to export', 'Add a drawing to export the sketch pad as a PNG.', 'warning', {
                        toast: true,
                        timer: 3000,
                    });
                }
                return;
            }

            const titleSource = document.querySelector('h1')?.textContent || 'workshop-pick-list';
            const safeTitle = String(titleSource)
                .trim()
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '') || 'workshop-pick-list';
            const link = document.createElement('a');
            link.href = dataUrl;
            link.download = `${safeTitle}-sketch-pad.png`;
            document.body.appendChild(link);
            link.click();
            link.remove();
        },
        refreshSavedRelative() {
            this.lastSavedRelative = window.SM.relativeTimeFromIso(this.lastSavedAtIso);
        },
        async submitBlueprintTaskAction(action) {
            if (this.saving || this.submitting || this.itemsEditMode || this.blueprintTaskAction !== ''
                || !['revert', 'amend'].includes(action)
                || (action === 'revert' && !this.taskListIsCustomized)) {
                return;
            }

            this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);
            this.blueprintTaskAction = action;
            await this.$nextTick();
            this.$refs.runSheetForm.requestSubmit();
            if (!this.submitting) {
                this.blueprintTaskAction = '';
            }
        },
        async submitForm(event) {
            if (!(event?.target instanceof HTMLFormElement) || this.saving || this.submitting) {
                return;
            }

            if (this.itemsEditMode) {
                this.saveError = 'Close the item editor before saving the workshop.';
                return;
            }

            this.submitting = true;
            this.autosaveTimer = window.SM.clearTimer(this.autosaveTimer);
            this.saveError = '';

            try {
                await this.syncCanvasStateForSave();
                event.target.submit();
            } catch (error) {
                this.submitting = false;
                this.saveError = 'Could not prepare the canvas data for saving.';
                if (this.blueprintTaskAction !== '') {
                    window.SM?.notice?.('Task list update failed', this.saveError, 'danger', {
                        toast: true,
                        timer: 3500,
                    });
                    this.blueprintTaskAction = '';
                }
            }
        },
    });

    if (window.Alpine?.data) {
        window.Alpine.data('workshopPickListPage', window.SM.workshopPickListPage);
    }
};

registerWorkshopPickListPage();
window.SM.whenAlpineReady(registerWorkshopPickListPage);
