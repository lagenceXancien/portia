# Kling (O1, O3 / Omni, v3, turbo)

Source: fal, Kling 3.0 prompting guide (https://blog.fal.ai/kling-3-0-prompting-guide/); O3 specifics partly unverified.

- Write a direction to a scene, not a list of objects: who does what, where, how the camera sees it.
- Single shot: subject + action, setting and time, camera (size, angle, one move), light. About 30–40 words is enough.
- Image-to-video: the image anchors identity, layout and any text on it; describe only how the scene evolves (motion, camera, expression change).
- Reference-to-video (O1/O3 reference endpoints): declare `[Character A: description]` at the very top, give each reference image its role, and reuse the same label in every shot.
- Multi-shot (v3/O3): a master line (look, place, characters) then numbered shots, each with framing + subject + motion + its duration; up to about 6 shots / 15 s per generation. Good for fast montages; use single shots for the hero shot.
- Dialogue (models with native audio): `[Character A, warm low voice]: "..."`, anchor the line to an action first; separate successive lines with "Immediately,".
- Negative prompt where the endpoint has it: short list of the things themselves ("blurry face, morphing hands, watermark, subtitles"). Kling may add music even when told not to: strip the audio in the edit if the music comes from elsewhere.
- Durations are usually 5 or 10 s; standard tiers for coverage, pro/4K for hero shots. Check prices in `list_media_models`: a 10 s clip on the higher tiers is one of the most expensive items of a film.
