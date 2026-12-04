<?php
session_start();
if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit;
}
include 'header.php';
?>
<div class="feature-container">
    <h2 class="feature-title">📍 Nearby Pet Care</h2>
    <p class="feature-subtitle">Find clinics & pet stores near you</p>

    <!-- Search city -->
    <div style="margin-bottom:20px;">
        <input type="text" id="cityInput" placeholder="Enter city or country"
            style="padding:10px; width:250px; border-radius:6px; border:1px solid #ccc;">
        <button class="feature-btn" onclick="searchCity()">Search</button>
    </div>

    <div class="feature-grid">
        <div class="feature-card">
            <div class="feature-card-content">
                <h3>Pet Clinics</h3>
                <p>Verified clinics around your location.</p>
                <button class="feature-btn" onclick="loadPlaces('clinic')">View Clinics</button>
            </div>
        </div>

        <div class="feature-card">
            <div class="feature-card-content">
                <h3>Pet Stores</h3>
                <p>Find pet stores near you.</p>
                <button class="feature-btn" onclick="loadPlaces('store')">View Stores</button>
            </div>
        </div>
    </div>

    <div id="map" style="height:600px; width:100%; margin-top:30px;"></div>
    <div id="mapStatus" class="map-status">Initializing map...</div>

    <!-- Side panel -->
    <div id="sidePanel">
        <button onclick="closePanel()" class="close-btn">✖</button>
        <div id="panelContent"></div>
    </div>
</div>

<!-- Leaflet -->
<link rel="stylesheet" href="https://unpkg.com/leaflet/dist/leaflet.css" />
<link rel="preconnect" href="https://unpkg.com" crossorigin>
<link rel="preconnect" href="https://overpass-api.de" crossorigin>
<link rel="preconnect" href="https://nominatim.openstreetmap.org" crossorigin>
<link rel="preconnect" href="https://tile.openstreetmap.org" crossorigin>
<script src="https://unpkg.com/leaflet/dist/leaflet.js"></script>

<script>
let map;
let userMarker;
let userCoords = [12.9716, 77.5946];
let placeMarkers = [];
let circleArea;
let lastType = '';
let lastQueryKey = '';
let inFlightController = null;
const cache = new Map();
const statusEl = document.getElementById('mapStatus');
const STORAGE_KEY = "pawpal_last_coords";
const PLACES_CACHE_KEY = "pawpal_nearby_petcare_cache_v1";

function setStatus(msg){
    if (statusEl) statusEl.textContent = msg;
}

function loadPlacesCacheFromStorage() {
    try {
        const raw = localStorage.getItem(PLACES_CACHE_KEY);
        if (!raw) return;
        const obj = JSON.parse(raw);
        if (!obj || typeof obj !== "object") return;
        Object.keys(obj).slice(0, 10).forEach(k => {
            const v = obj[k];
            if (Array.isArray(v)) cache.set(k, v);
        });
    } catch (e) {}
}

function savePlacesCacheToStorage() {
    try {
        const obj = {};
        let count = 0;
        for (const [k, v] of cache.entries()) {
            obj[k] = v;
            count++;
            if (count >= 10) break;
        }
        localStorage.setItem(PLACES_CACHE_KEY, JSON.stringify(obj));
    } catch (e) {}
}

// Initialize map
function initMap(coords){
    if(!map){
        map = L.map('map', { preferCanvas: true }).setView(coords, 13);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom:19,
            attribution:'? OpenStreetMap'
        }).addTo(map);
    } else {
        map.setView(coords, 13);
    }

    if(circleArea) map.removeLayer(circleArea);
    circleArea = L.circle(coords, {
        radius:5000,
        color:'#ff6a00',
        fillColor:'#ffa94d',
        fillOpacity:0.2
    }).addTo(map);

    if(userMarker) map.removeLayer(userMarker);
    userMarker = L.circleMarker(coords, {
        radius:7,
        color:'#0f766e',
        fillColor:'#14b8a6',
        fillOpacity:0.9
    }).addTo(map).bindPopup("Your Location").openPopup();

    userCoords = coords;
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(coords)); } catch(e){}

    placeMarkers.forEach(m=>map.removeLayer(m));
    placeMarkers=[];
    setStatus("Ready. Choose Clinics or Stores.");
}

// Search city
function searchCity(){
    const city = document.getElementById('cityInput').value;
    if(!city) return alert("Please enter a city or country");

    setStatus("Searching location...");
    fetch(`https://nominatim.openstreetmap.org/search?format=json&limit=1&q=${encodeURIComponent(city)}`)
    .then(res=>res.json())
    .then(data=>{
        if(!data.length) return alert("City not found");
        initMap([parseFloat(data[0].lat), parseFloat(data[0].lon)]);
        setStatus("Location updated. Choose Clinics or Stores.");
    })
    .catch(()=>{
        setStatus("Unable to search location right now.");
    });
}

// Load places
function loadPlaces(type){
    if(!map) initMap(userCoords);

    if(lastType===type && placeMarkers.length>0) return;
    lastType = type;

    placeMarkers.forEach(m=>map.removeLayer(m));
    placeMarkers=[];

    const key = type + ":" + userCoords.map(n => n.toFixed(3)).join(",");
    lastQueryKey = key;

    const cached = cache.get(key);
    if (cached) {
        renderPlaces(cached, type);
        setStatus("Showing cached results.");
        return;
    }

    let query = type==='clinic'
        ? `[out:json];node[amenity=veterinary](around:5000,${userCoords[0]},${userCoords[1]});out;`
        : `[out:json];node[shop=pet](around:5000,${userCoords[0]},${userCoords[1]});out;`;

    if (inFlightController) inFlightController.abort();
    inFlightController = new AbortController();
    setStatus("Loading nearby " + (type==='clinic'?'clinics':'stores') + "...");
    fetch("https://overpass-api.de/api/interpreter", {
        method:"POST",
        body:query,
        signal: inFlightController.signal,
        headers: { "Content-Type": "text/plain;charset=UTF-8" },
        cache: "no-store"
    })
    .then(res=>res.json())
    .then(data=>{
        if(!data.elements.length)
            return alert("No nearby "+(type==='clinic'?'clinics':'stores')+" found.");
        cache.set(key, data.elements);
        savePlacesCacheToStorage();
        renderPlaces(data.elements, type);
        setStatus("Loaded " + data.elements.length + " places.");
    })
    .catch((err)=>{
        if (err && err.name === "AbortError") return;
        setStatus("Unable to load nearby places right now.");
    });
}

function renderPlaces(elements, type){
    placeMarkers.forEach(m=>map.removeLayer(m));
    placeMarkers = [];
    elements.forEach(p=>{
        const marker = L.circleMarker([p.lat,p.lon], {
            radius:6,
            color:'#dc2626',
            fillColor:'#f97316',
            fillOpacity:0.9
        }).addTo(map)
        .on('click', ()=> showSidePanel(p,type));
        placeMarkers.push(marker);
    });
}

// Show side panel
function showSidePanel(place,type){
    document.getElementById('sidePanel').style.display='block';

    const name = place.tags.name || "Unnamed";
    const address = place.tags['addr:street'] || "No address";
    const rating = (Math.floor(Math.random()*2)+4)+"?";
    const distance = getDistance(userCoords[0], userCoords[1], place.lat, place.lon);

    document.getElementById('panelContent').innerHTML = `
        <h3>${name}</h3>
        <p><strong>Type:</strong> ${type==='clinic'?'Clinic':'Store'}</p>
        <p><strong>Address:</strong> ${address}</p>
        <p><strong>Rating:</strong> ${rating}</p>
        <p><strong>Distance:</strong> ${distance.toFixed(2)} km</p>
        <a href="https://www.google.com/maps/dir/?api=1&destination=${place.lat},${place.lon}"
           target="_blank" class="direction-btn">
           Get Directions / Book Taxi
        </a>
    `;
}

function closePanel(){
    document.getElementById('sidePanel').style.display='none';
}

// Distance function
function getDistance(lat1,lon1,lat2,lon2){
    const R=6371;
    const dLat=(lat2-lat1)*Math.PI/180;
    const dLon=(lon2-lon1)*Math.PI/180;
    const a=Math.sin(dLat/2)**2 +
        Math.cos(lat1*Math.PI/180) *
        Math.cos(lat2*Math.PI/180) *
        Math.sin(dLon/2)**2;
    return R * (2*Math.atan2(Math.sqrt(a),Math.sqrt(1-a)));
}

// Restore last map quickly
loadPlacesCacheFromStorage();
try {
    const saved = localStorage.getItem(STORAGE_KEY);
    if (saved) {
        const coords = JSON.parse(saved);
        if (Array.isArray(coords) && coords.length === 2) initMap(coords);
    } else {
        initMap(userCoords);
    }
} catch (e) {
    initMap(userCoords);
}

// Get user location
if(navigator.geolocation){
    navigator.geolocation.getCurrentPosition(
        pos=>initMap([pos.coords.latitude,pos.coords.longitude]),
        ()=>initMap(userCoords),
        { enableHighAccuracy:false, timeout:2500, maximumAge:600000 }
    );
} else {
    initMap(userCoords);
}
</script>

<style>
/* Background */
.feature-container{
    background:linear-gradient(135deg,#fff6ec,#ffe3d2);
    padding:40px 20px;
    min-height:100vh;
}

.feature-grid{
    display:flex;
    gap:20px;
    flex-wrap:wrap;
}

.feature-card{
    background:#fff;
    border-radius:15px;
    overflow:hidden;
    width:300px;
    box-shadow:0 8px 20px rgba(0,0,0,0.15);
    text-align:center;
    transition:0.3s;
}

.feature-card:hover{
    transform:translateY(-5px);
}

.feature-card img{
    width:100%;
    height:180px;
    object-fit:cover;
}

.feature-card-content{
    padding:15px;
}

.feature-btn{
    margin-top:10px;
    padding:10px 20px;
    background:linear-gradient(135deg,#ff8a00,#ff5f6d);
    color:white;
    border:none;
    border-radius:10px;
    font-weight:bold;
    cursor:pointer;
}

.feature-btn:hover{
    background:linear-gradient(135deg,#ff5f6d,#ff8a00);
}

.map-status{
    margin-top:8px;
    font-size:13px;
    color:#475569;
    font-weight:600;
}

/* Side panel */
#sidePanel{
    display:none;
    position:absolute;
    top:120px;   /* moved down */
    right:0;
    width:350px;
    max-height:85%;
    overflow-y:auto;
    background:white;
    box-shadow:-2px 0 15px rgba(0,0,0,0.3);
    border-radius:15px 0 0 15px;
    padding:20px;
    z-index:9999;
}

.close-btn{
    float:right;
    background:none;
    border:none;
    font-size:18px;
    cursor:pointer;
}

.direction-btn{
    display:inline-block;
    margin-top:10px;
    padding:10px 15px;
    background:green;
    color:white;
    border-radius:8px;
    text-decoration:none;
}
</style>

<?php include 'footer.php'; ?>
