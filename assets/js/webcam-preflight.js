import {
    cameraFailureEvent,
    createFaceDetector,
    openCamera,
    runFaceDetection,
    stopCamera,
} from './webcam.js';

const form = document.getElementById('exam-start-form');
const video = document.getElementById('webcam-preview');
const enableButton = document.getElementById('webcam-enable');
const startButton = document.getElementById('exam-start-button');
const status = document.getElementById('webcam-status');
const faceStatus = document.getElementById('webcam-face-status');

if (form && video && enableButton && startButton && status && faceStatus) {
    const csrfToken = form.dataset.csrfToken;
    const preflightUrl = new URL(
        form.getAttribute('action') || window.location.href,
        window.location.href
    );
    let stream = null;
    let detector = null;
    let stopDetection = null;
    let isReady = false;
    let isSubmitting = false;
    let detectionFailed = false;
    let cameraInterrupted = false;

    const setStatus = (message) => {
        status.textContent = message;
    };

    const invalidatePreflight = () => {
        if (isReady) {
            isReady = false;
            startButton.disabled = true;
            const body = new FormData();
            body.set('csrf_token', csrfToken);
            body.set('action', 'webcam_not_ready');
            fetch(preflightUrl.href, { method: 'POST', body, credentials: 'same-origin' }).catch(() => {
                setStatus('Webcam verification expired. Enable the webcam again before starting.');
            });
        }
    };

    const stopCurrentCamera = () => {
        if (stopDetection) {
            stopDetection();
            stopDetection = null;
        }
        if (detector) {
            detector.close();
            detector = null;
        }
        const currentStream = stream;
        stream = null;
        video.srcObject = null;
        stopCamera(currentStream);
    };

    const verifyPreflight = async () => {
        const body = new FormData();
        body.set('csrf_token', csrfToken);
        body.set('action', 'webcam_ready');
        const response = await fetch(preflightUrl.href, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        if (!response.ok || response.status !== 204 || response.redirected) {
            const responseBody = (await response.text()).trim().replace(/\s+/g, ' ').slice(0, 300);
            throw new Error(
                `Preflight request to ${response.url} returned HTTP ${response.status}`
                + (response.redirected ? ' after a redirect' : '')
                + (responseBody ? `: ${responseBody}` : '')
            );
        }
        isReady = true;
        startButton.disabled = false;
        setStatus('Webcam and face detection are ready. Keep the camera enabled during the examination.');
    };

    enableButton.addEventListener('click', async () => {
        enableButton.disabled = true;
        startButton.disabled = true;
        detectionFailed = false;
        cameraInterrupted = false;
        setStatus('Requesting camera access and preparing face detection…');
        stopCurrentCamera();
        try {
            stream = await openCamera(video);
            const currentStream = stream;
            const track = stream.getVideoTracks()[0];
            track.addEventListener('ended', () => {
                if (isSubmitting || stream !== currentStream) {
                    return;
                }
                cameraInterrupted = true;
                invalidatePreflight();
                setStatus('The camera stopped. Reconnect it and enable the webcam again.');
                enableButton.disabled = false;
            });
            track.addEventListener('mute', () => {
                if (stream !== currentStream) {
                    return;
                }
                cameraInterrupted = true;
                invalidatePreflight();
                setStatus('The camera is temporarily unavailable. Check the connection and enable it again.');
                enableButton.disabled = false;
            });
            track.addEventListener('unmute', () => {
                if (stream !== currentStream) {
                    return;
                }
                setStatus('Camera signal restored. Re-enable the webcam to verify it again.');
                enableButton.disabled = false;
            });

            detector = await createFaceDetector();
            if (cameraInterrupted || stream !== currentStream || track.readyState !== 'live' || track.muted) {
                throw new Error('The camera was interrupted during verification.');
            }
            stopDetection = runFaceDetection(video, detector, (state) => {
                const labels = {
                    no_face: 'No face detected. Position yourself in the camera view.',
                    one_face: 'One face detected.',
                    multiple_faces: 'Multiple faces detected.',
                };
                faceStatus.textContent = labels[state];
            }, (error) => {
                console.error('Pre-examination face detection failed.', error);
                detectionFailed = true;
                invalidatePreflight();
                setStatus('Face detection could not start. Check your connection and try again.');
                enableButton.disabled = false;
            });
            if (detectionFailed) {
                throw new Error('Face detection failed to initialize.');
            }
            await verifyPreflight();
        } catch (error) {
            console.error('Webcam preflight failed.', error);
            invalidatePreflight();
            stopCurrentCamera();
            if (error.name === 'NotAllowedError' || error.name === 'SecurityError') {
                setStatus('Camera permission is required. Allow camera access, then try again.');
            } else if (error.message.startsWith('Preflight request returned HTTP')) {
                setStatus(error.message);
            } else {
                setStatus('The camera or face-detection service could not be started. Try again.');
            }
            enableButton.disabled = false;
        }
    });

    form.addEventListener('submit', (event) => {
        const track = stream ? stream.getVideoTracks()[0] : null;
        if (!isReady || !track || track.readyState !== 'live' || video.videoWidth === 0) {
            event.preventDefault();
            invalidatePreflight();
            setStatus('Enable a working webcam before starting the examination.');
            enableButton.disabled = false;
            return;
        }
        isSubmitting = true;
    });

    window.addEventListener('pagehide', () => {
        if (!isSubmitting) {
            invalidatePreflight();
        }
        stopCurrentCamera();
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            isReady = false;
            isSubmitting = false;
            startButton.disabled = true;
            enableButton.disabled = false;
            setStatus('Enable the webcam again before starting the examination.');
        }
    });
}
