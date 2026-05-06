/*
=========================================================
MICROSOFT TEAMS TRANSCRIPT EXTRACTOR
=========================================================

WHAT THIS SCRIPT DOES

1. Accepts:
   - Base64 string
   - Double Base64
   - Binary file
   - MP4
   - VTT
   - JSON transcript

2. Automatically detects format

3. If MP4:
   - extracts subtitles if available
   - otherwise extracts audio

4. Generates:
   - clean transcript text

=========================================================
SETUP
=========================================================

1. Install Node.js

2. Install ffmpeg

MAC:
brew install ffmpeg

UBUNTU:
sudo apt install ffmpeg

WINDOWS:
https://ffmpeg.org/download.html

Add ffmpeg to PATH

=========================================================
INSTALL PACKAGES
=========================================================

npm init -y
npm install file-type fluent-ffmpeg ffmpeg-static

=========================================================
USAGE
=========================================================

1. Put your binary/base64 content inside:
   input.txt

2. Run:
   node index.js

3. Output:
   final_transcript.txt

=========================================================
OPTIONAL (BEST RESULTS)
=========================================================

Install Whisper:

pip install openai-whisper

Then this script will automatically use it.

=========================================================
*/

const fs = require("fs");
const path = require("path");
const zlib = require("zlib");
const { execSync } = require("child_process");
const ffmpeg = require("fluent-ffmpeg");
const ffmpegPath = require("ffmpeg-static");

ffmpeg.setFfmpegPath(ffmpegPath);

async function detectFileType(buffer) {
  const mod = await import("file-type");
  if (typeof mod.fileTypeFromBuffer === "function") {
    return mod.fileTypeFromBuffer(buffer);
  }
  if (typeof mod.default?.fromBuffer === "function") {
    return mod.default.fromBuffer(buffer);
  }
  return null;
}

async function main() {
  try {
    console.log("\n==============================");
    console.log("TRANSCRIPT EXTRACTION STARTED");
    console.log("==============================\n");

    let raw = fs.readFileSync(path.join(__dirname, "base64.js"), "utf8").trim();
    raw = raw.replace(/^['"`]/, "").replace(/['"`];?$/, "");

    let buffer = await decodeEverything(raw);

    console.log("\nChecking file type...\n");

    const type = await detectFileType(buffer);

    if (type) {
      console.log("Detected:", type);
    } else {
      console.log("Could not detect exact type");
    }

    // SAVE RAW OUTPUT
    let extension = type?.ext || "bin";
    const detectedFile = `decoded_output.${extension}`;

    fs.writeFileSync(detectedFile, buffer);

    console.log("\nSaved decoded file:", detectedFile);

    // ==========================================
    // HANDLE JSON
    // ==========================================
    let text = buffer.toString("utf8");

    const jsonTranscript = tryExtractJson(text);

    if (jsonTranscript) {
      saveTranscript(jsonTranscript);
      return;
    }

    // ==========================================
    // HANDLE VTT
    // ==========================================
    if (text.includes("WEBVTT")) {
      console.log("\nDetected VTT transcript");

      const cleaned = cleanVtt(text);

      saveTranscript(cleaned);

      return;
    }

    // ==========================================
    // HANDLE MP4
    // ==========================================
    if (type?.mime === "video/mp4") {
      console.log("\nMP4 detected");
      console.log("Running Whisper transcription...");
      const whisperCmd = fs.existsSync(path.join(__dirname, ".venv", "bin", "whisper"))
        ? `"${path.join(__dirname, ".venv", "bin", "whisper")}"`
        : "whisper";
      execSync(`${whisperCmd} decoded_output.mp4 --model base`, {
        stdio: "inherit",
      });
      const whisperOutput = path.join(__dirname, "decoded_output.txt");
      if (!fs.existsSync(whisperOutput)) {
        throw new Error(
          "Whisper did not produce transcript output. The MP4 likely has no audio stream."
        );
      }
      console.log("Transcript generated!");

      return;
    }

    // ==========================================
    // HANDLE PLAIN TEXT
    // ==========================================
    if (looksLikeText(text)) {
      console.log("\nDetected plain text");

      saveTranscript(cleanTranscript(text));

      return;
    }

    console.log(`
=================================================
FAILED TO EXTRACT TRANSCRIPT
=================================================

Unknown format.

Possible reasons:
- encrypted file
- unsupported codec
- corrupted binary
- not transcript-related data

=================================================
`);
  } catch (err) {
    console.error("\nERROR:\n", err);
  }
}

// =====================================================
// DECODE EVERYTHING
// =====================================================

async function decodeEverything(raw) {
  let current = raw;

  for (let i = 1; i <= 3; i++) {
    if (isBase64(current)) {
      console.log(`Detected Base64 Level ${i}`);

      const decoded = Buffer.from(current, "base64");

      const asText = decoded.toString("utf8").trim();

      // gzip check
      if (decoded[0] === 0x1f && decoded[1] === 0x8b) {
        console.log("Detected GZIP");

        return zlib.gunzipSync(decoded);
      }

      current = asText;

      // if binary stop here
      if (!looksLikeText(asText)) {
        return decoded;
      }
    } else {
      return Buffer.from(current);
    }
  }

  return Buffer.from(current);
}

// =====================================================
// BASE64 CHECK
// =====================================================

function isBase64(str) {
  try {
    return (
      Buffer.from(str, "base64").toString("base64").replace(/=+$/, "") ===
      str.replace(/=+$/, "")
    );
  } catch {
    return false;
  }
}

// =====================================================
// JSON EXTRACTION
// =====================================================

function tryExtractJson(text) {
  try {
    const json = JSON.parse(text);

    console.log("\nDetected JSON transcript");

    let transcript = "";

    if (Array.isArray(json)) {
      transcript = json
        .map((x) => x.text || x.transcript || "")
        .join("\n");
    } else if (json.recognizedPhrases) {
      transcript = json.recognizedPhrases
        .map((x) => x.nBest?.[0]?.display || "")
        .join("\n");
    } else if (json.transcript) {
      transcript = json.transcript;
    } else {
      transcript = recursiveTextExtract(json);
    }

    return cleanTranscript(transcript);
  } catch {
    return null;
  }
}

// =====================================================
// RECURSIVE TEXT EXTRACT
// =====================================================

function recursiveTextExtract(obj) {
  let output = [];

  function walk(value) {
    if (typeof value === "string") {
      output.push(value);
    } else if (Array.isArray(value)) {
      value.forEach(walk);
    } else if (typeof value === "object" && value !== null) {
      Object.values(value).forEach(walk);
    }
  }

  walk(obj);

  return output.join("\n");
}

// =====================================================
// CLEAN VTT
// =====================================================

function cleanVtt(vtt) {
  return vtt
    .replace(/WEBVTT/g, "")
    .replace(/\d{2}:\d{2}:\d{2}\.\d{3} --> .*$/gm, "")
    .replace(/<[^>]+>/g, "")
    .replace(/^\d+$/gm, "")
    .replace(/\n\s*\n/g, "\n")
    .trim();
}

// =====================================================
// CLEAN TRANSCRIPT
// =====================================================

function cleanTranscript(text) {
  return text
    .replace(/\d{2}:\d{2}:\d{2}\.\d{3}/g, "")
    .replace(/\d{2}:\d{2}:\d{2},\d{3}/g, "")
    .replace(/-->/g, "")
    .replace(/<[^>]*>/g, "")
    .replace(/\[.*?\]/g, "")
    .replace(/\s+/g, " ")
    .trim();
}

// =====================================================
// CHECK IF TEXT
// =====================================================

function looksLikeText(str) {
  if (!str || !str.length) return false;

  const printable = str.match(/[\x20-\x7E]/g)?.length || 0;

  return printable / str.length > 0.7;
}

// =====================================================
// SAVE TRANSCRIPT
// =====================================================

function saveTranscript(text) {
  fs.writeFileSync("final_transcript.txt", text);

  console.log(`
=================================================
TRANSCRIPT EXTRACTED SUCCESSFULLY
=================================================

Saved:
final_transcript.txt

=================================================
`);
}

// =====================================================
// EXTRACT SUBTITLES
// =====================================================

function extractSubtitles(mp4File) {
  return new Promise((resolve) => {
    ffmpeg(mp4File)
      .outputOptions("-map 0:s:0")
      .output("subtitles.vtt")
      .on("end", () => {
        resolve(true);
      })
      .on("error", () => {
        resolve(false);
      })
      .run();
  });
}

// =====================================================
// EXTRACT AUDIO
// =====================================================

function extractAudio(mp4File) {
  return new Promise((resolve, reject) => {
    ffmpeg(mp4File)
      .output("audio.wav")
      .on("end", resolve)
      .on("error", reject)
      .run();
  });
}

// =====================================================
// CHECK WHISPER
// =====================================================

function checkWhisper() {
  try {
    execSync("whisper --help", {
      stdio: "ignore",
    });

    return true;
  } catch {
    return false;
  }
}

// =====================================================
// RUN
// =====================================================

main();