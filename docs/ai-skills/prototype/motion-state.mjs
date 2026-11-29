// Development-only reducer. This module neither makes requests nor changes provider state.
export const initialState = Object.freeze({status:'idle', attempt:0});
export function transition(state, event) {
  if (event.type === 'start' && (state.status === 'idle' || state.status === 'failed')) {
    return {status:'pending', attempt:state.attempt+1};
  }
  if (event.attempt !== state.attempt) return state;
  if (state.status === 'pending') {
    if (event.type === 'confirmed' && event.verified === true) return {...state,status:'confirmed'};
    if (event.type === 'rejected' && event.definitive === true) return {...state,status:'failed'};
    if (['timeout','network-error','unverified','rejected'].includes(event.type)) return {...state,status:'unknown'};
    if (event.type === 'confirmed') return {...state,status:'unknown'};
  }
  if (state.status === 'unknown' && event.type === 'status-result') {
    if (event.verified === true && event.outcome === 'confirmed') return {...state,status:'confirmed'};
    if (event.verified === true && event.outcome === 'not-created') return {...state,status:'failed'};
  }
  return state;
}
