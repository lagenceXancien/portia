'use strict';

function subtitleTimestamp(seconds, decimalSeparator) {
    const numericSeconds = Number(seconds);
    const milliseconds = Math.max(
        0,
        Math.round((Number.isFinite(numericSeconds) ? numericSeconds : 0) * 1000),
    );
    const hours = Math.floor(milliseconds / 3_600_000);
    const minutes = Math.floor((milliseconds % 3_600_000) / 60_000);
    const wholeSeconds = Math.floor((milliseconds % 60_000) / 1000);
    const remainder = milliseconds % 1000;

    return [
        String(hours).padStart(2, '0'),
        String(minutes).padStart(2, '0'),
        String(wholeSeconds).padStart(2, '0'),
    ].join(':') + decimalSeparator + String(remainder).padStart(3, '0');
}

function segments(transcription) {
    return Array.isArray(transcription?.content?.segments)
        ? transcription.content.segments
        : [];
}

function cueText(segment) {
    return String(segment?.text ?? '')
        .replace(/\r\n?/g, '\n')
        .trim();
}

export function transcriptionToVtt(transcription) {
    const cues = segments(transcription).map((segment, index) => [
        String(index + 1),
        `${subtitleTimestamp(segment?.start, '.')} --> ${subtitleTimestamp(segment?.end, '.')}`,
        cueText(segment),
    ].join('\n'));

    return `WEBVTT\n\n${cues.join('\n\n')}${cues.length ? '\n' : ''}`;
}

export function transcriptionToSrt(transcription) {
    const cues = segments(transcription).map((segment, index) => [
        String(index + 1),
        `${subtitleTimestamp(segment?.start, ',')} --> ${subtitleTimestamp(segment?.end, ',')}`,
        cueText(segment),
    ].join('\n'));

    return `${cues.join('\n\n')}${cues.length ? '\n' : ''}`;
}

export function buildTranscriptionExport(transcription, format) {
    switch (format) {
        case 'vtt':
            return {
                content: transcriptionToVtt(transcription),
                extension: 'vtt',
                mimeType: 'text/vtt',
            };

        case 'srt':
            return {
                content: transcriptionToSrt(transcription),
                extension: 'srt',
                mimeType: 'application/x-subrip',
            };

        case 'text':
            return {
                content: String(transcription?.content?.text ?? ''),
                extension: 'txt',
                mimeType: 'text/plain',
            };

        default:
            throw new RangeError(`Unsupported transcription export format: ${format}`);
    }
}
