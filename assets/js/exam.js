import {
    cameraFailureEvent,
    createFaceDetector,
    openCamera,
    runFaceDetection,
    stopCamera,
} from './webcam.js';

const timer = document.getElementById('exam-countdown');
const form = document.getElementById('exam-answer-form');
const submitButton = document.getElementById('submit-exam');
const answerSaveStatus = document.getElementById('answer-save-status');
const content = document.getElementById('exam-content');
const video = document.getElementById('exam-webcam-preview');
const webcamStatus = document.getElementById('exam-webcam-status');
const faceStatus = document.getElementById('exam-face-status');
const webcamWarning = document.getElementById('exam-webcam-warning');
const monitoringIndicator = document.getElementById('ai-monitoring-indicator');
const retryButton = document.getElementById('exam-webcam-retry');
const monitoringConnectionStatus = document.getElementById('monitoring-connection-status');

if (
    timer && form && submitButton && content && video && webcamStatus && faceStatus
    && webcamWarning && monitoringIndicator && retryButton && monitoringConnectionStatus
) {
    const attemptId = Number.parseInt(form.dataset.attemptId || '', 10);
    const csrfToken = form.dataset.csrfToken || '';
    const answerFormUrl = new URL(
        form.getAttribute('action') || window.location.href,
        window.location.href
    );
    const eventEndpoint = 'monitoring_event.php';
    const eventQueue = [];
    let sendingEvents = false;
    let retryTimeout = 0;
    let stream = null;
    let observedTrack = null;
    let detector = null;
    let stopDetection = null;
    let cameraReady = false;
    let monitoringConnected = true;
    let terminalMonitoringError = false;
    let isSubmitting = false;
    let streamEndReported = false;
    let cameraInterrupted = false;

    const remainingSeconds = Number.parseInt(timer.dataset.remainingSeconds || '', 10);
    const deadline = performance.now() + Math.max(0, Number.isFinite(remainingSeconds) ? remainingSeconds : 0) * 1000;
    const serverTimeOrigin = Number.parseInt(timer.dataset.serverNowEpoch || '', 10) * 1000;
    const monotonicTimeOrigin = performance.now();
    const eventTimestamp = () => new Date(
        (Number.isFinite(serverTimeOrigin) ? serverTimeOrigin : Date.now())
        + performance.now() - monotonicTimeOrigin
    ).toISOString();

    const updateMonitoringIndicator = () => {
        if (terminalMonitoringError) {
            monitoringIndicator.dataset.state = 'warning';
            monitoringIndicator.textContent = 'AI Monitoring Error';
        } else if (!monitoringConnected) {
            monitoringIndicator.dataset.state = 'warning';
            monitoringIndicator.textContent = 'AI Monitoring Reconnecting';
        } else if (cameraReady) {
            monitoringIndicator.dataset.state = 'active';
            monitoringIndicator.textContent = 'AI Monitoring Active';
        } else if (cameraInterrupted) {
            monitoringIndicator.dataset.state = 'warning';
            monitoringIndicator.textContent = 'AI Monitoring Paused';
        } else {
            monitoringIndicator.dataset.state = 'starting';
            monitoringIndicator.textContent = 'AI Monitoring Starting';
        }
    };

    const showExamWhenReady = () => {
        updateMonitoringIndicator();
        content.hidden = !(cameraReady && monitoringConnected && !terminalMonitoringError);
    };

    const setCameraUnavailable = (message, retryLabel = 'Reconnect webcam') => {
        cameraReady = false;
        webcamStatus.textContent = message;
        webcamWarning.textContent = message;
        webcamWarning.hidden = false;
        retryButton.textContent = retryLabel;
        retryButton.hidden = false;
        showExamWhenReady();
    };

    const eventPayload = (event) => JSON.stringify({
        attempt_id: attemptId,
        event_type: event.eventType,
        occurred_at: event.occurredAt,
    });

    const sendMonitoringEvent = (event, keepalive) => fetch(eventEndpoint, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: Boolean(keepalive),
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken,
        },
        body: eventPayload(event),
    });

    const scheduleEventRetry = () => {
        if (retryTimeout || terminalMonitoringError) {
            return;
        }
        retryTimeout = window.setTimeout(() => {
            retryTimeout = 0;
            flushMonitoringEvents();
        }, 2500);
    };

    async function flushMonitoringEvents() {
        if (sendingEvents || terminalMonitoringError) {
            return;
        }
        sendingEvents = true;
        try {
            while (eventQueue.length > 0) {
                const event = eventQueue[0];
                const response = await sendMonitoringEvent(event, false);
                if (response.status === 403 || response.status === 409) {
                    terminalMonitoringError = true;
                    cameraReady = false;
                    webcamStatus.textContent = 'This examination is no longer active. Monitoring has stopped.';
                    monitoringConnectionStatus.hidden = false;
                    monitoringConnectionStatus.textContent = 'The server rejected monitoring events for this attempt. Contact your teacher if this is unexpected.';
                    webcamWarning.textContent = monitoringConnectionStatus.textContent;
                    webcamWarning.hidden = false;
                    showExamWhenReady();
                    stopWebcam();
                    return;
                }
                if (response.status === 429) {
                    throw new Error('Monitoring event limit reached temporarily.');
                }
                if (response.status >= 400 && response.status < 500) {
                    terminalMonitoringError = true;
                    cameraReady = false;
                    webcamStatus.textContent = 'The server rejected a monitoring event. Contact your teacher before continuing.';
                    monitoringConnectionStatus.hidden = false;
                    monitoringConnectionStatus.textContent = 'Monitoring could not be verified, so the examination remains locked.';
                    webcamWarning.textContent = monitoringConnectionStatus.textContent;
                    webcamWarning.hidden = false;
                    showExamWhenReady();
                    stopWebcam();
                    return;
                }
                if (!response.ok) {
                    throw new Error(`Monitoring event request failed (${response.status}).`);
                }
                eventQueue.shift();
            }
            monitoringConnected = true;
            monitoringConnectionStatus.hidden = true;
            if (cameraReady && !terminalMonitoringError) {
                webcamWarning.hidden = true;
            }
            showExamWhenReady();
        } catch (error) {
            console.error('Exam monitoring event could not be sent.', error);
            monitoringConnected = false;
            monitoringConnectionStatus.hidden = false;
            webcamWarning.textContent = 'Monitoring connection lost. The examination is locked until event reporting resumes.';
            webcamWarning.hidden = false;
            showExamWhenReady();
            scheduleEventRetry();
        } finally {
            sendingEvents = false;
            if (eventQueue.length > 0 && !retryTimeout && !terminalMonitoringError) {
                scheduleEventRetry();
            }
        }
    }

    const queueEvent = (eventType) => {
        if (!attemptId || terminalMonitoringError) {
            return;
        }
        eventQueue.push({
            eventType,
            occurredAt: eventTimestamp(),
        });
        flushMonitoringEvents();
    };

    const stopFaceDetection = () => {
        if (stopDetection) {
            stopDetection();
            stopDetection = null;
        }
        if (detector) {
            detector.close();
            detector = null;
        }
    };

    const stopWebcam = () => {
        cameraReady = false;
        stopFaceDetection();
        const currentStream = stream;
        stream = null;
        observedTrack = null;
        video.srcObject = null;
        stopCamera(currentStream);
        showExamWhenReady();
    };

    const handleCameraFailure = (
        eventType,
        message,
        keepLiveStream = false,
        retryLabel = 'Reconnect webcam'
    ) => {
        cameraInterrupted = true;
        queueEvent(eventType);
        setCameraUnavailable(message, retryLabel);
        if (keepLiveStream) {
            stopFaceDetection();
        } else {
            stopWebcam();
        }
    };

    const observeCameraTrack = (currentStream, track) => {
        if (observedTrack === track) {
            return;
        }
        observedTrack = track;
        track.addEventListener('mute', () => {
            if (isSubmitting || stream !== currentStream) {
                return;
            }
            cameraInterrupted = true;
            queueEvent('camera_disconnected');
            setCameraUnavailable('Camera signal lost. Reconnect the webcam to continue.');
        });
        track.addEventListener('unmute', () => {
            if (isSubmitting || stream !== currentStream) {
                return;
            }
            queueEvent('camera_reconnected');
            cameraInterrupted = false;
            cameraReady = Boolean(detector && track.readyState === 'live');
            webcamStatus.textContent = cameraReady
                ? 'Camera reconnected. Keep it enabled throughout the examination.'
                : 'Camera signal restored. Reconnect the webcam to continue.';
            if (cameraReady && monitoringConnected && !terminalMonitoringError) {
                webcamWarning.hidden = true;
            }
            retryButton.hidden = !cameraReady;
            showExamWhenReady();
        });
        track.addEventListener('ended', () => {
            if (isSubmitting || stream !== currentStream || streamEndReported) {
                return;
            }
            cameraInterrupted = true;
            streamEndReported = true;
            queueEvent('camera_stream_ended');
            setCameraUnavailable('The camera stream ended. Reconnect the webcam to continue.');
            stopWebcam();
        });
    };

    const startWebcam = async (isReconnection = false) => {
        const existingTrack = stream ? stream.getVideoTracks()[0] : null;
        const canReuseStream = Boolean(
            stream
            && video.srcObject === stream
            && existingTrack
            && existingTrack.readyState === 'live'
            && !existingTrack.muted
        );
        const shouldLogReconnection = isReconnection || (!canReuseStream && cameraInterrupted);
        retryButton.hidden = true;
        webcamStatus.textContent = 'Connecting to your camera and starting face detection…';
        faceStatus.textContent = 'Face detection is starting.';
        webcamWarning.hidden = true;
        streamEndReported = false;
        cameraReady = false;
        stopFaceDetection();
        if (!canReuseStream) {
            stopWebcam();
            try {
                stream = await openCamera(video);
            } catch (error) {
                handleCameraFailure(cameraFailureEvent(error), error.name === 'NotAllowedError' || error.name === 'SecurityError'
                    ? 'Camera permission is required to continue. Allow access and reconnect.'
                    : 'The camera could not be opened. Check the connection and reconnect.');
                return;
            }
        }

        cameraInterrupted = false;
        const currentStream = stream;
        const track = stream.getVideoTracks()[0];
        observeCameraTrack(currentStream, track);

        try {
            const faceDetector = await createFaceDetector();
            if (cameraInterrupted || stream !== currentStream || track.readyState !== 'live' || track.muted) {
                faceDetector.close();
                if (!cameraInterrupted && stream === currentStream) {
                    handleCameraFailure('camera_disconnected', 'The camera was interrupted. Reconnect it to continue.');
                }
                return;
            }
            detector = faceDetector;
            let faceDetectionFailed = false;
            stopDetection = runFaceDetection(video, detector, (state) => {
                const labels = {
                    no_face: ['No face detected.', 'face_no_face'],
                    one_face: ['One face detected.', 'face_one'],
                    multiple_faces: ['Multiple faces detected.', 'face_multiple'],
                };
                const [label, eventType] = labels[state];
                faceStatus.textContent = label;
                queueEvent(eventType);
            }, (error) => {
                console.error('Exam face detection stopped.', error);
                faceDetectionFailed = true;
                handleCameraFailure(
                    'face_detection_failed',
                    'Face detection stopped. Retry face detection to continue.',
                    true,
                    'Retry face detection'
                );
            });
            if (faceDetectionFailed) {
                stopFaceDetection();
                return;
            }
        } catch (error) {
            console.error('Exam face detector could not be initialized.', error);
            if (!cameraInterrupted && stream === currentStream) {
                handleCameraFailure(
                    'face_detection_failed',
                    'Face detection could not start. Retry face detection to continue.',
                    true,
                    'Retry face detection'
                );
            }
            return;
        }

        cameraReady = true;
        webcamStatus.textContent = 'Camera and face detection are active. Keep the camera enabled throughout the examination.';
        retryButton.hidden = true;
        if (monitoringConnected && !terminalMonitoringError) {
            webcamWarning.hidden = true;
        }
        if (shouldLogReconnection) {
            queueEvent('camera_reconnected');
        }
        showExamWhenReady();
    };

    retryButton.addEventListener('click', () => startWebcam());

    if (navigator.permissions && typeof navigator.permissions.query === 'function') {
        navigator.permissions.query({ name: 'camera' })
            .then((permission) => {
                permission.addEventListener('change', () => {
                    if (permission.state === 'denied' && !isSubmitting) {
                        handleCameraFailure('camera_permission_lost', 'Camera permission was revoked. Allow access and reconnect to continue.');
                    }
                });
            })
            .catch((error) => {
                console.warn('This browser does not expose camera permission-change events.', error);
            });
    }

    const renderTimer = () => {
        const remaining = Math.max(0, Math.ceil((deadline - performance.now()) / 1000));
        const hours = Math.floor(remaining / 3600);
        const minutes = Math.floor((remaining % 3600) / 60);
        const seconds = remaining % 60;
        timer.textContent = hours > 0
            ? `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`
            : `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;

        if (remaining === 0 && !isSubmitting) {
            form.requestSubmit(submitButton);
        }
    };

    form.addEventListener('submit', (event) => {
        const submitter = event.submitter;
        if (submitter && submitter.value === 'save_answers') {
            event.preventDefault();
            submitter.disabled = true;
            answerSaveStatus.textContent = 'Saving answers…';
            const body = new FormData(form);
            body.set('action', 'save_answers');
            fetch(answerFormUrl.href, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).then(async (response) => {
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.error || 'Your answers could not be saved.');
                }
                if (result.status === 'saved') {
                    answerSaveStatus.textContent = 'Your answers have been saved.';
                    return;
                }
                if (result.redirect) {
                    isSubmitting = true;
                    stopWebcam();
                    window.location.assign(result.redirect);
                    return;
                }
                throw new Error('The server returned an unexpected answer-save status.');
            }).catch((error) => {
                answerSaveStatus.textContent = error.message;
                console.error('Answers could not be saved.', error);
            }).finally(() => {
                submitter.disabled = false;
            });
            return;
        }
        isSubmitting = true;
        stopWebcam();
    });

    window.addEventListener('pagehide', () => {
        if (!isSubmitting && stream && stream.getVideoTracks().some((track) => track.readyState === 'live') && !streamEndReported) {
            streamEndReported = true;
            sendMonitoringEvent({
                eventType: 'camera_stream_ended',
                occurredAt: eventTimestamp(),
            }, true).catch((error) => {
                console.warn('Camera termination event could not be sent while leaving the exam.', error);
            });
        }
        stopWebcam();
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && !isSubmitting) {
            startWebcam(true);
        }
    });

    renderTimer();
    window.setInterval(renderTimer, 1000);
    startWebcam();
}
