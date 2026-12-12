import { FaceDetector, FilesetResolver } from 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.3.0';

const wasmPath = 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.3.0/wasm';
const modelPath = 'https://storage.googleapis.com/mediapipe-models/face_detector/blaze_face_short_range/float16/1/blaze_face_short_range.tflite';

export async function createFaceDetector() {
    const vision = await FilesetResolver.forVisionTasks(wasmPath);
    return FaceDetector.createFromOptions(vision, {
        baseOptions: {
            modelAssetPath: modelPath,
            delegate: 'CPU',
        },
        runningMode: 'VIDEO',
        minDetectionConfidence: 0.5,
    });
}

export async function openCamera(video) {
    if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
        throw new DOMException('Camera access is not available in this browser context.', 'NotSupportedError');
    }

    const stream = await navigator.mediaDevices.getUserMedia({
        audio: false,
        video: {
            facingMode: 'user',
            width: { ideal: 640 },
            height: { ideal: 480 },
        },
    });
    try {
        video.srcObject = stream;
        await video.play();

        if (video.videoWidth === 0 || video.videoHeight === 0) {
            await new Promise((resolve, reject) => {
                const finish = (error) => {
                    window.clearTimeout(timeout);
                    video.removeEventListener('loadedmetadata', checkDimensions);
                    video.removeEventListener('loadeddata', checkDimensions);
                    if (error) {
                        reject(error);
                    } else {
                        resolve();
                    }
                };
                const checkDimensions = () => {
                    if (video.videoWidth > 0 && video.videoHeight > 0) {
                        finish();
                    }
                };
                const timeout = window.setTimeout(
                    () => finish(new Error('The camera did not produce a video frame.')),
                    5000
                );
                video.addEventListener('loadedmetadata', checkDimensions);
                video.addEventListener('loadeddata', checkDimensions);
                checkDimensions();
            });
        }

        const track = stream.getVideoTracks()[0];
        if (!track || track.readyState !== 'live') {
            throw new DOMException('The camera stream is not active.', 'NotReadableError');
        }
        return stream;
    } catch (error) {
        stream.getTracks().forEach((mediaTrack) => mediaTrack.stop());
        video.srcObject = null;
        throw error;
    }
}

export function faceStateFor(result) {
    const count = Array.isArray(result.detections) ? result.detections.length : 0;
    if (count === 0) {
        return 'no_face';
    }
    return count === 1 ? 'one_face' : 'multiple_faces';
}

export function runFaceDetection(video, detector, onState, onError) {
    let active = true;
    let timeoutId = 0;
    let lastVideoTime = -1;
    let candidateState = null;
    let candidateSince = 0;
    let reportedState = null;

    const tick = () => {
        if (!active) {
            return;
        }
        try {
            if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA && video.currentTime !== lastVideoTime) {
                lastVideoTime = video.currentTime;
                const state = faceStateFor(detector.detectForVideo(video, performance.now()));
                if (state !== candidateState) {
                    candidateState = state;
                    candidateSince = performance.now();
                } else if (state !== reportedState && performance.now() - candidateSince >= 750) {
                    reportedState = state;
                    onState(state);
                }
            }
        } catch (error) {
            active = false;
            onError(error);
            return;
        }
        timeoutId = window.setTimeout(tick, 250);
    };

    tick();
    return () => {
        active = false;
        window.clearTimeout(timeoutId);
    };
}

export function cameraFailureEvent(error) {
    if (error && ['NotAllowedError', 'SecurityError'].includes(error.name)) {
        return 'camera_permission_lost';
    }
    return 'camera_disconnected';
}

export function stopCamera(stream) {
    if (stream) {
        stream.getTracks().forEach((track) => track.stop());
    }
}
