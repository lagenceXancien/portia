import api from './api';
import { ApiError } from '../api';

/**
 * Sends a recording and waits for its transcription (04/12). The server
 * answers at once and transcribes behind, as a front proxy hangs up after
 * 100 s: the job is asked again until it ends, with the transcription or
 * the error the upload would have had.
 *
 * @param {FormData} body
 * @param {Object} [options] - passed to api.post and api.get (errorHandler)
 */
export async function transcribe(body, options = {}) {
    let response = await api.post('/ai/transcriptions', body, options);

    while (response.status === 202) {
        const job = response.data.id;
        await new Promise((resolve) => setTimeout(resolve, 2000));
        try {
            response = await api.get(`/ai/transcriptions/jobs/${job}`, {}, options);
        } catch (error) {
            // A network blip is not a failure: the transcription goes on server side.
            if (error instanceof ApiError) throw error;
            response = { status: 202, data: { id: job } };
        }
    }

    return response;
}
